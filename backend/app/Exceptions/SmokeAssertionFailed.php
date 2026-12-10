<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An `ai:smoke` check got an answer from the provider that is not the shape the app relies on.
 * The message is a short readable reason.
 */
class SmokeAssertionFailed extends RuntimeException {}
