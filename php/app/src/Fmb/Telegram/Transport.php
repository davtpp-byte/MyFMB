<?php
declare(strict_types=1);

namespace Fmb\Telegram;

/** Delivers one message to the administrator's chat. Throws RuntimeException on failure. */
interface Transport
{
    /** @param list<list<array<string,string>>> $buttons inline keyboard rows */
    public function send(string $chatId, string $text, array $buttons): void;
}
