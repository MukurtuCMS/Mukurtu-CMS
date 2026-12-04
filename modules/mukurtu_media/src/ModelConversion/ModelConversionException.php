<?php

declare(strict_types=1);

namespace Drupal\mukurtu_media\ModelConversion;

/**
 * A 3D model file that can't be converted to GLB.
 *
 * The message is for the log, in English. The reason is one of the class
 * constants, for anything shown to people.
 */
final class ModelConversionException extends \RuntimeException {

  /**
   * The file is damaged, incomplete, or not the format its name says.
   */
  public const DAMAGED = 'damaged';

  /**
   * A kind of file the converter doesn't read, such as a Gaussian splat.
   */
  public const UNSUPPORTED = 'unsupported';

  /**
   * Conversion didn't finish, after several tries.
   */
  public const TIME = 'time';

  public function __construct(string $message, public readonly string $reason = self::DAMAGED) {
    parent::__construct($message);
  }

}
