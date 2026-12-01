<?php

declare(strict_types=1);

namespace Frootbox\Ext\Core\FrootboxDe\Hub;

/**
 * Signing in or a message about access failed. The message is German and
 * meant for the person; status and code go to the hub as a problem.
 */
final class AccessException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $problem,
        string $message,
    ) {
        parent::__construct($message);
    }
}
