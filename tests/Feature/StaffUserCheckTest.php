<?php

use App\Http\Controllers\Controller;
use App\Models\CustomerAccount;
use App\Models\StoreCustomer;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->controller = new class extends Controller
    {
        public function signedIn(Request $request): User
        {
            return $this->staffUser($request);
        }
    };
    $this->request = fn (mixed $user): Request => tap(new Request, fn (Request $request) => $request->setUserResolver(fn (): mixed => $user));
});

test('a controller gets the signed-in employee', function (): void {
    $employee = User::factory()->make();

    expect($this->controller->signedIn(($this->request)($employee)))->toBe($employee);
});

test('a controller for staff refuses store customers and visitors', function (?object $visitor): void {
    try {
        $this->controller->signedIn(($this->request)($visitor));
    } catch (HttpException $exception) {
        $status = $exception->getStatusCode();
    }

    expect($status ?? null)->toBe(403);
})->with([
    'a registered store customer' => fn (): StoreCustomer => new StoreCustomer,
    'a customer account' => fn (): CustomerAccount => new CustomerAccount,
    'nobody signed in' => fn (): ?object => null,
]);
