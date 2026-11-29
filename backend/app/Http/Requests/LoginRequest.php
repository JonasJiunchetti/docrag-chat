<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    private const MAX_ATTEMPTS = 5;

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to log the user in with the given login callback. Unknown email,
     * wrong password and a deactivated account all fail with the same message.
     *
     * @param  Closure(string, string): bool  $attempt  receives the lowercased email and the password
     *
     * @throws ValidationException
     * @throws ThrottleRequestsException
     */
    public function authenticate(Closure $attempt): void
    {
        $this->ensureIsNotRateLimited();

        $attempted = $attempt(Str::lower($this->string('email')->toString()), $this->string('password')->toString());

        if (! $attempted) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
    }

    private function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), self::MAX_ATTEMPTS)) {
            return;
        }

        event(new Lockout($this));

        $retryAfter = RateLimiter::availableIn($this->throttleKey());

        throw new ThrottleRequestsException(trans('auth.throttle', ['seconds' => $retryAfter, 'minutes' => 1]), headers: ['Retry-After' => $retryAfter]);
    }

    private function throttleKey(): string
    {
        return Str::lower($this->string('email')->toString()).'|'.$this->ip();
    }
}
