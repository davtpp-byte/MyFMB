<?php
declare(strict_types=1);

namespace Fmb\Telegram;

use RuntimeException;

/** The Bot API as the registration needs it. Implementations must not expose the token in their results. */
interface BotApi
{
    /**
     * @param array<string,string> $params
     * @return array{http_status:int, ok:bool, result:mixed}
     * @throws RuntimeException with a fixed category message only
     */
    public function call(string $method, array $params): array;
}
