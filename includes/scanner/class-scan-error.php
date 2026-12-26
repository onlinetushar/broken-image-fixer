<?php
/**
 * Storage failure.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * Raised when results could not be saved. The batch is retried and never counted as done.
 */
final class Scan_Error extends \RuntimeException {}
