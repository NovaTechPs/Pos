<?php

namespace App\Services;

use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The subscription of a standalone desktop store, checked without internet.
 *
 * An activation code is "<payload>.<signature>", both base64url: the payload is "<machine code>|<YYYYMMDD>",
 * the last day the subscription works on that computer, signed with the WaslaPOS team's Ed25519 private key.
 * A new store works for a trial period first. The latest time the device has seen is kept, so turning the
 * computer's clock back does not bring an ended subscription back.
 */
class StandaloneLicense
{
    private const STATE_FILE = 'standalone/license.json';

    private const MACHINE_FILE = 'standalone/machine-id';

    /** Seconds the clock must move forward before the latest seen time is written again. */
    private const SEEN_WRITE_INTERVAL = 3600;

    /**
     * @return array{state: 'trial'|'active'|'expired', expires_on: CarbonImmutable, days_left: int, warning: bool}
     */
    public function status(): array
    {
        $state = $this->state();
        $today = $this->now($state)->startOfDay();
        $licensed = isset($state['code']) ? $this->verify($state['code']) : null;

        if ($licensed !== null && $licensed->gte($today)) {
            $expiresOn = $licensed;
            $kind = 'active';
        } else {
            $trialStarted = $this->trialStartedAt($state) ?? $today;
            $trialEnds = $trialStarted->startOfDay()->addDays(max(0, (int) config('standalone.trial_days')) - 1);
            $expiresOn = $licensed !== null && $licensed->gt($trialEnds) ? $licensed : $trialEnds;
            $kind = $trialEnds->gte($today) ? 'trial' : 'expired';
        }
        $daysLeft = $kind === 'expired' ? 0 : (int) $today->diffInDays($expiresOn) + 1;

        return [
            'state' => $kind,
            'expires_on' => $expiresOn,
            'days_left' => $daysLeft,
            'warning' => $kind === 'trial' || ($kind === 'active' && $daysLeft <= (int) config('standalone.warning_days')),
        ];
    }

    public function expired(): bool
    {
        return $this->status()['state'] === 'expired';
    }

    /** Starts the trial; called once when the store is created on the device. */
    public function startTrial(): void
    {
        $state = $this->state();
        $state['trial_started_at'] ??= now()->getTimestamp();
        $this->save($state);
    }

    /**
     * Keeps a valid code for this computer and returns the last day it unlocks.
     *
     * @throws RuntimeException when the code is invalid, belongs to another computer or has already ended.
     */
    public function activate(string $code): CarbonImmutable
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        $expiresOn = $this->verify($code);
        if ($expiresOn === null) {
            throw new RuntimeException('كود التفعيل غير صحيح أو أنه لجهاز آخر.');
        }
        $state = $this->state();
        if ($expiresOn->lt($this->now($state)->startOfDay())) {
            throw new RuntimeException('انتهت مدة كود التفعيل هذا. اطلب كودًا جديدًا.');
        }
        $state['code'] = $code;
        $this->save($state);

        return $expiresOn;
    }

    /** The code the store owner sends to the WaslaPOS team to receive an activation code, as XXXX-XXXX-XXXX-XXXX. */
    public function machineCode(): string
    {
        $source = (string) config('standalone.machine_id');
        if ($source === '') {
            $disk = Storage::disk('local');
            if (! $disk->exists(self::MACHINE_FILE)) {
                $disk->put(self::MACHINE_FILE, Str::random(40));
            }
            $source = (string) $disk->get(self::MACHINE_FILE);
        }

        return implode('-', str_split(strtoupper(substr(hash('sha256', 'wasla-standalone|'.$source), 0, 16)), 4));
    }

    /** Signs an activation code; only where the private key is set (the WaslaPOS team's own server). */
    public static function issue(string $machineCode, CarbonImmutable $expiresOn): string
    {
        $privateKey = base64_decode((string) config('standalone.private_key'), true);
        if ($privateKey === false || strlen($privateKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('Set STANDALONE_LICENSE_PRIVATE_KEY to issue activation codes.');
        }
        $payload = self::normalizeMachineCode($machineCode).'|'.$expiresOn->format('Ymd');

        return self::encode($payload).'.'.self::encode(sodium_crypto_sign_detached($payload, $privateKey));
    }

    public static function normalizeMachineCode(string $machineCode): string
    {
        $code = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $machineCode) ?? '');
        if (strlen($code) !== 16) {
            throw new RuntimeException('رمز الجهاز يتكون من 16 خانة، مثل ABCD-1234-EF56-7890.');
        }

        return implode('-', str_split($code, 4));
    }

    /** The last day a code unlocks on this computer, or null when it is not a valid code for it. */
    private function verify(string $code): ?CarbonImmutable
    {
        $parts = explode('.', $code);
        $publicKey = base64_decode((string) config('standalone.public_key'), true);
        if (count($parts) !== 2 || $publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }
        [$payload, $signature] = [self::decode($parts[0]), self::decode($parts[1])];
        if ($payload === null || $signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, $payload, $publicKey)) {
            return null;
        }
        if (preg_match('/^([0-9A-F]{4}(?:-[0-9A-F]{4}){3})\|(\d{8})$/', $payload, $match) !== 1
            || $match[1] !== $this->machineCode()) {
            return null;
        }
        $expiresOn = CarbonImmutable::createFromFormat('!Ymd', $match[2]);

        return $expiresOn === false ? null : $expiresOn;
    }

    /**
     * The current time, never earlier than the latest time this device has seen.
     *
     * @param  array<string, mixed>  $state
     */
    private function now(array &$state): CarbonImmutable
    {
        $now = now()->getTimestamp();
        $seen = (int) ($state['last_seen_at'] ?? 0);
        if ($now - $seen >= self::SEEN_WRITE_INTERVAL) {
            $state['last_seen_at'] = $now;
            $this->save($state);
        }

        return CarbonImmutable::createFromTimestamp(max($now, $seen), config('app.timezone'));
    }

    /**
     * When the trial began: the earlier of the saved start and the first store's creation, so removing the
     * license file does not start a new trial.
     *
     * @param  array<string, mixed>  $state
     */
    private function trialStartedAt(array $state): ?CarbonImmutable
    {
        $starts = array_filter([
            isset($state['trial_started_at']) ? CarbonImmutable::createFromTimestamp((int) $state['trial_started_at'], config('app.timezone')) : null,
            ($created = Tenant::query()->min('created_at')) !== null ? CarbonImmutable::parse($created) : null,
        ]);

        return $starts === [] ? null : min($starts);
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $contents = Storage::disk('local')->get(self::STATE_FILE);
        $state = $contents === null ? [] : json_decode($contents, true);

        return is_array($state) ? $state : [];
    }

    /** @param  array<string, mixed>  $state */
    private function save(array $state): void
    {
        Storage::disk('local')->put(self::STATE_FILE, json_encode($state, JSON_THROW_ON_ERROR));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): ?string
    {
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return $bytes === false ? null : $bytes;
    }
}
