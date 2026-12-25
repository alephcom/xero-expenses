<?php

namespace App\Services\Documents;

use RuntimeException;

/** The message is safe to show to the person who uploaded the file. */
class UnsupportedDocumentException extends RuntimeException {}
