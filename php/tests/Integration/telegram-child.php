<?php
declare(strict_types=1);

/** Child process for TelegramOutboxTest: presses one callback id once, the same way a webhook would. */
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/Support.php';

use Fmb\Db;
use Fmb\Telegram\Callbacks;

Db::setConnection(Db::open((string) getenv('FMB_TEST_DSN'), (string) getenv('FMB_TEST_USER'), (string) getenv('FMB_TEST_PASSWORD')));
$clock = getenv('FMB_CHILD_NOW') ?: 'now'; // the test passes its own clock; a press at real time when unset
$result = Callbacks::handle((string) getenv('FMB_CHILD_CALLBACK'), new DateTimeImmutable($clock, new DateTimeZone('UTC')));
echo json_encode(['text' => $result['text']]), "\n";
