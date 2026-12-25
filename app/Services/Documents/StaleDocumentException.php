<?php

namespace App\Services\Documents;

use RuntimeException;

/** The document changed after the form was loaded. */
class StaleDocumentException extends RuntimeException {}
