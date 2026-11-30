<?php

namespace App\Support\Catalogue;

use RuntimeException;

/** The uploaded product file could not be read (damaged, password-protected, not a spreadsheet). */
class UnreadableImportFile extends RuntimeException {}
