<?php

namespace App\Console\Commands;

use App\Models\BranchSyncOperation;
use App\Services\BranchSyncCredentials;
use App\Services\DeviceRecords;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

#[Signature('branch-sync:push {--tenant=} {--branch=} {--operation=} {--force : Upload even when this device uploads only on request}')]
#[Description('Send pending local branch operations to the central server.')]
class PushBranchSyncOperations extends Command
{
    /** Cache key of why the last upload failed, shown on the upload page. */
    public const LAST_FAILURE = 'branch-sync-last-failure';

    public function handle(BranchSyncCredentials $credentials): int
    {
        if (config('branch-sync.mode') !== 'edge') {
            $this->error('Branch synchronization push is available only in edge mode.');

            return self::FAILURE;
        }

        $connections = $credentials->all();
        if ($connections === []) {
            $this->error('Sign in online with an employee account to prepare branch synchronization.');

            return self::FAILURE;
        }
        $result = self::SUCCESS;
        foreach ($connections as $connection) {
            if (($this->option('tenant') !== null && $connection['tenant_id'] !== (int) $this->option('tenant'))
                || ($this->option('branch') !== null && $connection['branch_id'] !== (int) $this->option('branch'))) {
                continue;
            }
            if ($this->pushForBranch($connection) !== self::SUCCESS) {
                $result = self::FAILURE;
            }
        }
        BranchSyncOperation::clearPendingUploadMarkerWhenIdle();

        return $result;
    }

    /** @param array{tenant_id: int, branch_id: int, token: string} $connection */
    private function pushForBranch(array $connection): int
    {
        if (! $this->option('force') && app(DeviceRecords::class)->uploadsManually($connection['tenant_id'])) {
            $this->info('This device uploads only on request.');

            return self::SUCCESS;
        }

        $serverUrl = rtrim((string) config('branch-sync.server_url'), '/');
        $token = $connection['token'];

        if ($serverUrl === '' || $token === '') {
            $this->error('Set BRANCH_SYNC_SERVER_URL and BRANCH_SYNC_TOKEN on this branch server.');

            return self::FAILURE;
        }

        if (parse_url($serverUrl, PHP_URL_SCHEME) !== 'https') {
            $this->error('BRANCH_SYNC_SERVER_URL must use HTTPS to protect the device token.');

            return self::FAILURE;
        }

        $pending = BranchSyncOperation::query()
            ->when($connection['tenant_id'] > 0, fn ($query) => $query->where('tenant_id', $connection['tenant_id']))
            ->when($connection['branch_id'] > 0, fn ($query) => $query->where('branch_id', $connection['branch_id']))
            ->where('status', 'pending');
        if ($this->option('operation') !== null) {
            $target = (clone $pending)->where('operation_uuid', $this->option('operation'))->first();
            if (! $target) {
                return self::SUCCESS;
            }
            // A return frees stock the sale may need, and a new customer must exist before their invoice.
            $hasEarlierNeeded = (clone $pending)->where('id', '<', $target->id)
                ->where(fn ($query) => $query->where('operation_type', 'party.created')
                    ->orWhere(fn ($sales) => $sales->where('operation_type', 'sale.upsert')->where('payload->order->type', 'return')))->exists();
            if ($hasEarlierNeeded) {
                $pending->where('id', '<=', $target->id);
            } else {
                $pending->whereKey($target->id);
            }
        }
        $operations = $pending
            ->orderBy('id')
            ->limit(100)
            ->get();

        if ($operations->isEmpty()) {
            $this->info('No pending branch operations.');

            return self::SUCCESS;
        }

        // From here the server may receive them even when no answer comes back, so they can no longer be edited.
        $neverSent = $operations->whereNull('received_at')->modelKeys();
        BranchSyncOperation::query()->whereKey($neverSent)->update(['received_at' => now()]);
        $operations->each(fn (BranchSyncOperation $operation) => $operation->increment('attempts'));
        $operations = $operations->fresh();

        // Uploads started from the cashier's screen must stay short; the desktop's background sync
        // process may wait longer so a large backlog queued while offline can finish after reconnecting.
        $interactive = config('app.desktop') && ! app()->runningInConsole() && ! $this->option('force');
        try {
            $response = Http::acceptJson()
                ->withToken($token)
                ->connectTimeout($interactive ? 1 : 3)
                ->timeout($interactive ? 4 : 30)
                ->post($serverUrl.'/api/branch-sync/operations', [
                    'operations' => $operations->map(fn (BranchSyncOperation $operation): array => [
                        'operation_uuid' => $operation->operation_uuid,
                        'operation_type' => $operation->operation_type,
                        'payload' => $operation->payload,
                    ])->all(),
                ]);
        } catch (\Throwable $exception) {
            // cURL errors 6 and 7: the server was never reached, so nothing was sent.
            if ($exception instanceof ConnectionException && preg_match('/cURL error [67]\b/', $exception->getMessage())) {
                BranchSyncOperation::query()->whereKey($neverSent)->where('status', 'pending')->update(['received_at' => null]);
            }
            Cache::put(self::LAST_FAILURE, 'لا يوجد اتصال بالسيرفر. العمليات محفوظة على الجهاز.');
            $this->warn('Central server is unavailable. Operations remain queued locally.');

            return self::SUCCESS;
        }

        if (! $response->successful()) {
            Cache::put(self::LAST_FAILURE, match ($response->status()) {
                401, 403 => 'يلزم تسجيل الدخول من جديد قبل الترحيل.',
                422 => 'لم يقبل السيرفر العمليات. انشر آخر تحديث على السيرفر ثم أعد الترحيل.',
                default => 'لم يستطع السيرفر استلام العمليات ('.$response->status().'). حاول بعد قليل.',
            });
            $this->warn('Central server did not accept the batch. Operations remain queued locally.');

            return self::SUCCESS;
        }

        Cache::forget(self::LAST_FAILURE);
        $statuses = $response->json('accepted', []);
        $results = $response->json('results', []);
        $messages = $response->json('messages', []);
        foreach ($operations as $operation) {
            $status = $statuses[$operation->operation_uuid] ?? null;
            if (! in_array($status, ['synced', 'conflict'], true)) {
                continue;
            }

            $result = $results[$operation->operation_uuid] ?? null;
            DB::transaction(function () use ($operation, $status, $messages, $result): void {
                if ($status === 'synced' && $operation->operation_type === 'party.created' && is_array($result)) {
                    app(DeviceRecords::class)->applyPartyResult($operation, $result);
                }
                if ($status === 'synced' && $operation->operation_type === 'product.created' && is_array($result)) {
                    app(DeviceRecords::class)->applyProductResult($operation, $result);
                }
                $operation->forceFill([
                    'status' => $status,
                    'processed_at' => $status === 'synced' ? now() : null,
                    'result' => is_array($result) ? $result : null,
                    'last_error' => $status === 'conflict'
                        ? mb_substr((string) ($messages[$operation->operation_uuid] ?? 'Central server reported a synchronization conflict.'), 0, 2000)
                        : null,
                ])->save();
            });
        }

        $this->info('Branch synchronization batch sent.');

        return self::SUCCESS;
    }
}
