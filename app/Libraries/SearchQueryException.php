<?php

namespace App\Libraries;

use RuntimeException;

/**
 * Thrown when an API search request is malformed. The message is the one the
 * API returns to the client.
 */
class SearchQueryException extends RuntimeException
{
}
