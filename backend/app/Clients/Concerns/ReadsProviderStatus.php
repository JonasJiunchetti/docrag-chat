<?php

namespace App\Clients\Concerns;

use Illuminate\Http\Client\RequestException;
use Throwable;

trait ReadsProviderStatus
{
    /**
     * The HTTP status the provider answered with, found anywhere in the exception chain
     * (laravel/ai wraps the HTTP exception in its own).
     */
    private function providerStatus(Throwable $e): ?int
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof RequestException) {
                return $current->response->status();
            }
        }

        return null;
    }
}
