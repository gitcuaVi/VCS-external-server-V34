<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A RocketChat audit file that can never be read as it is (broken JSON, missing
 * or malformed fields). Trying again cannot help, so the file is set aside.
 */
class InvalidRocketChatAuditRecordException extends RuntimeException {}
