<?php
/**
 * Conflict signal.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

defined( 'ABSPATH' ) || exit;

/**
 * Stops a save when someone else changed the content first. The message is a reason code.
 */
final class Repair_Conflict extends \RuntimeException {}
