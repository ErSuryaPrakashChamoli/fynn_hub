<?php

namespace App\Services\Seo;

use RuntimeException;

/**
 * The rank-check provider refused FLI's account or could not be reached,
 * so no check could be sent or read. The message is meant for members and
 * holds no credential.
 */
class RankProviderException extends RuntimeException {}
