<?php

namespace App\Services\Payments;

use RuntimeException;

/**
 * The payment provider refused a request or could not be reached. The
 * message is meant for platform administrators and holds no credential.
 */
class PaymentProviderException extends RuntimeException {}
