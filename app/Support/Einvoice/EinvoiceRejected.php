<?php

namespace App\Support\Einvoice;

use RuntimeException;

/** The portal (or the connection to it) refused the request; the message is shown to the manager. */
class EinvoiceRejected extends RuntimeException {}
