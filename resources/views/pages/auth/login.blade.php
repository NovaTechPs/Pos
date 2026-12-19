<x-layouts::auth :title="__('Log in')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="config('app.desktop') ? 'تسجيل دخول الموظف' : __('Log in to your account')" :description="config('branch-sync.mode') === 'standalone' ? 'سجّل الدخول بحساب الموظف على هذا الجهاز.' : (config('app.desktop') ? 'سجّل الدخول بحساب الموظف. يلزم الإنترنت عند الدخول لأول مرة.' : __('Enter your email and password below to log in'))" />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        @if (! config('app.desktop'))
            <x-passkey-verify />
        @endif

        <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-6" data-login-progress>
            @csrf

            <!-- Email Address -->
            <flux:input
                name="email"
                :label="__('Email address')"
                :value="old('email')"
                type="email"
                required
                autofocus
                autocomplete="email"
                placeholder="email@example.com"
            />

            <!-- Password -->
            <div class="relative">
                <flux:input
                    name="password"
                    :label="__('Password')"
                    type="password"
                    required
                    autocomplete="current-password"
                    :placeholder="__('Password')"
                    viewable
                />

                @if (Route::has('password.request'))
                    <flux:link class="absolute top-0 text-sm end-0" :href="route('password.request')" wire:navigate>
                        {{ __('Forgot your password?') }}
                    </flux:link>
                @endif
            </div>

            <!-- Remember Me -->
            @if (config('branch-sync.mode') === 'edge')
                <flux:input name="code" label="رمز التحقق بخطوتين (إذا كان مفعّلًا)" inputmode="numeric" autocomplete="one-time-code" maxlength="6" />
            @endif

            {{-- Ticked by default: shop devices (POS handhelds) must stay signed in after the idle session ends. --}}
            <flux:checkbox name="remember" :label="__('Remember me')" :checked="old('remember', true)" data-login-remember />

            <div class="flex items-center justify-end">
                <flux:button variant="primary" type="submit" class="w-full" data-test="login-button">
                    <span data-login-label>{{ __('Log in') }}</span>
                    <span data-login-pending hidden>جارٍ إرسال طلب الدخول…</span>
                </flux:button>
            </div>
            <p data-login-status hidden role="status" aria-live="polite" class="text-center text-sm text-blue-700 dark:text-blue-300"></p>
        </form>

        @if (Route::has('register'))
        <div class="space-x-1 text-sm text-center rtl:space-x-reverse text-zinc-600 dark:text-zinc-400">
            <span>{{ __('Don\'t have an account?') }}</span>
            <flux:link :href="route('register')" wire:navigate>{{ __('Sign up') }}</flux:link>
        </div>
        @endif
    </div>
</x-layouts::auth>
