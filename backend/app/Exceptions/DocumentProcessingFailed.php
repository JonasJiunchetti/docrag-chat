<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An expected failure: the document can't be processed and retrying won't help.
 * The message is written for the admin and is stored as the document's failure reason;
 * the technical cause, if any, goes to the log through the previous exception.
 */
class DocumentProcessingFailed extends RuntimeException {}
