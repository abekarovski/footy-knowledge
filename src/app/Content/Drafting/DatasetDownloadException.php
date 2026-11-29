<?php

namespace App\Content\Drafting;

use RuntimeException;

/**
 * A dataset file DatasetFetcher could not download: an HTTP error or a failed connection (the HTTP client's exception
 * as previous). The message names the raw URL at its pinned commit.
 */
class DatasetDownloadException extends RuntimeException {}
