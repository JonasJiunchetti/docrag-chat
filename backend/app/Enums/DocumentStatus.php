<?php

namespace App\Enums;

/**
 * processing → ready | failed; nothing moves a document back in M2 (specs/architecture.md "Document lifecycle").
 */
enum DocumentStatus: string
{
    case Processing = 'processing';
    case Ready = 'ready';
    case Failed = 'failed';
}
