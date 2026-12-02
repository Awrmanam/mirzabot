<?php
/**
 * CLI-only Mirza broadcast worker.
 *
 * Uses the existing cronbot/users.json and cronbot/info queue format written
 * by admin.php. This worker NEVER deletes bot users, purchases or invoices.
 *
 * Each finished delivery is checkpointed immediately. Retryable errors retain
 * the head of the queue, while permanent recipient errors are logged and
 * skipped. Global/message errors pause the campaign, preventing spam loops.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
chdir(__DIR__);
date_default_timezone_set('Asia/Tehran');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';

$queueFile = __DIR__ . '/users.json';
$infoFile = __DIR__ . '/info';
$pauseFile = __DIR__ . '/broadcast_paused.json';
$logFile = __DIR__ . '/broadcast_cli.log';
$lockPath = __DIR__ . '/broadcast_cli.lock';

function bcLog(string $line): void
{
    global $logFile;
    @file_put_contents($logFile, date('c') . ' ' . $line . "\n", FILE_APPEND | LOCK_EX);
    echo $line . PHP_EOL;
}
function bcWriteQueue(string $path, array $queue): bool
{
    $tmp = $path . '.tmp.' . getmypid();
    $data = json_encode(array_values($queue), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($data === false) return false;
    if (file_put_contents($tmp, $data, LOCK_EX) !== strlen($data)) {
        @unlink($tmp);
        return false;
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}
function bcPause(string $hash, string $reason): void
{
    global $pauseFile;
    @file_put_contents($pauseFile, json_encode([
        'campaign_hash' => $hash, 'reason' => substr($reason, 0, 300),
        'at' => date('c'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}
function bcMarkup(string $choice, array $labels): ?string
{
    if ($choice === 'none' || $choice === '') return null;
    $actions = [
        'buy' => ['buy', $labels['text_sell'] ?? '🛒 خرید سرویس'],
        'start' => ['start', 'شروع'],
        'usertestbtn' => ['usertestbtn', $labels['text_usertest'] ?? 'تست رایگان'],
        'helpbtn' => ['helpbtn', $labels['text_help'] ?? 'راهنما'],
        'affiliatesbtn' => ['affiliatesbtn', $labels['text_affiliates'] ?? 'زیرمجموعه‌گیری'],
        'addbalance' => ['Add_Balance', $labels['text_Add_Balance'] ?? 'افزایش موجودی'],
    ];
    if (!isset($actions[$choice])) return null;
    [$callback, $label] = $actions[$choice];
    if (!is_string($label) || trim($label) === '') $label = 'ورود به ربات';
    return json_encode(['inline_keyboard' => [[
        ['text' => $label, 'callback_data' => $callback]
    ]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

$lockHandle = @fopen($lockPath, 'c');
if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    bcLog('SKIP lock held/unavailable');
    exit(0);
}

if (!is_file($queueFile) || !is_file($infoFile)) {
    exit(0);
}
if (!is_writable($queueFile) || !is_writable(__DIR__)) {
    bcLog('ERROR queue or cronbot directory is not writable by the cron user');
    exit(1);
}
$rawInfo = file_get_contents($infoFile);
$rawQueue = file_get_contents($queueFile);
$info = json_decode((string) $rawInfo, true);
$users = json_decode((string) $rawQueue, true);
if (!is_array($info) || !is_array($users) || !array_is_list($users) ||
    !isset($info['type'], $info['id_admin']) ||
    !in_array($info['type'], ['sendmessage','forwardmessage','xdaynotmessage','unpinmessage'], true)) {
    bcLog('ERROR invalid campaign info or users.json; not touching queue');
    exit(1);
}
$campaignHash = hash('sha256', (string) $rawInfo);
if (is_file($pauseFile)) {
    $paused = json_decode((string) file_get_contents($pauseFile), true);
    if (is_array($paused) && ($paused['campaign_hash'] ?? '') === $campaignHash) {
        bcLog('PAUSED: ' . ($paused['reason'] ?? 'unknown'));
        exit(0);
    }
    // Old pause marker belongs to a different campaign.
    @unlink($pauseFile);
}

$admin = (string) $info['id_admin'];
if (count($users) === 0) {
    // All recipients were already checkpointed in a previous invocation.
    @unlink($queueFile);
    @unlink($infoFile);
    telegram('sendMessage', [
        'chat_id' => $admin, 'text' => '✅ ارسال همگانی به پایان رسید. صف خالی شد.'
    ]);
    bcLog('COMPLETED queue was already empty');
    exit(0);
}

$labels = [];
try {
    $stmt = $pdo->query("SELECT id_text, text FROM textbot
        WHERE id_text IN ('text_sell','text_usertest','text_help','text_affiliates','text_Add_Balance')");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $labels[$row['id_text']] = $row['text'];
    }
} catch (Throwable $e) {
    bcLog('WARNING text labels query failed: ' . $e->getMessage());
}

$type = (string) $info['type'];
$choice = (string) ($info['btnmessage'] ?? 'none');
if (in_array($type, ['sendmessage', 'xdaynotmessage'], true) &&
    $choice !== 'none' && $choice !== '' && bcMarkup($choice, $labels) === null) {
    bcPause($campaignHash, 'Unknown broadcast button type: ' . $choice);
    bcLog('PAUSED unknown broadcast button type');
    exit(1);
}
$success = 0;
$skipped = 0;
$retry = 0;
$initial = count($users);
$maxPerRun = 12;  // 12 users/minute by cron, safely below Telegram bulk limits

for ($i = 0; $i < $maxPerRun && count($users) > 0; $i++) {
    // Stop immediately if admin canceled or replaced the campaign.
    if (!is_file($infoFile) || !is_file($queueFile) ||
        hash('sha256', (string) file_get_contents($infoFile)) !== $campaignHash) {
        bcLog('STOP campaign was canceled or replaced by admin');
        break;
    }
    $entry = $users[0];
    $userId = is_array($entry) ? ($entry['id'] ?? null) : $entry;
    if (!is_scalar($userId) || !preg_match('/^[0-9]{4,19}$/D', (string) $userId)) {
        array_shift($users);
        if (!bcWriteQueue($queueFile, $users)) {
            bcLog('ERROR unable to checkpoint invalid ID');
            exit(1);
        }
        $skipped++;
        continue;
    }

    $response = ['ok' => false, 'description' => 'Unknown operation'];
    if ($type === 'forwardmessage') {
        $response = telegram('forwardMessage', [
            'from_chat_id' => $admin,
            'chat_id' => $userId,
            'message_id' => (int) ($info['message'] ?? 0),
        ]);
    } elseif ($type === 'unpinmessage') {
        $response = telegram('unpinAllChatMessages', ['chat_id' => $userId]);
    } else {
        $req = [
            'chat_id' => $userId,
            'text' => (string) ($info['message'] ?? ''),
            'parse_mode' => 'HTML',
        ];
        $markup = bcMarkup($choice, $labels);
        if ($markup !== null) $req['reply_markup'] = $markup;
        $response = telegram('sendMessage', $req);
    }
    $ok = is_array($response) && !empty($response['ok']);
    $errorCode = (int) ($response['error_code'] ?? 0);
    $description = substr((string) ($response['description'] ?? 'unknown'), 0, 200);

    if (!$ok) {
        // A recipient who blocked the bot is an undeliverable message, not a
        // reason to delete the actual customer from Mirza's database.
        $permanent = ($errorCode === 403 || 
            ($errorCode === 400 && preg_match('/chat not found|user is deactivated/i', $description)));
        if (!$permanent) {
            $reason = 'Telegram ' . ($errorCode ?: '?') . ' ' . $description;
            if ($errorCode === 400) {
                bcPause($campaignHash, $reason);
                bcLog('PAUSED global/payload 400 error, first affected user ID ' . $userId . ': ' . $reason);
                telegram('sendMessage', [
                    'chat_id' => $admin,
                    'text' => "⏸ ارسال همگانی متوقف شد: خطای محتوای پیام یا فوروارد.\n" .
                        "صف محفوظ است. جزئیات در لاگ سرور است."
                ]);
            } else {
                bcLog('RETRY next cron, user ID ' . $userId . ': ' . $reason);
            }
            $retry++;
            break;
        }
        bcLog('SKIP undeliverable recipient ' . $userId . ': ' . $errorCode . ' ' . $description);
        $skipped++;
    } else {
        $success++;
        if (($info['pingmessage'] ?? '') === 'yes' && $type !== 'unpinmessage') {
            telegram('pinChatMessage', [
                'chat_id' => $userId,
                'message_id' => (int) ($response['result']['message_id'] ?? 0),
                'disable_notification' => true,
            ]);
        }
    }

    // Only checkpoint after success or a definite permanent recipient failure.
    // Preserve the record on temporary errors so it can be retried.
    if (!is_file($infoFile) ||
        hash('sha256', (string) file_get_contents($infoFile)) !== $campaignHash) {
        bcLog('STOP canceled before checkpoint; no queue was rewritten');
        break;
    }
    array_shift($users);
    if (!bcWriteQueue($queueFile, $users)) {
        bcLog('ERROR unable to checkpoint queue (possible single recipient retry)');
        exit(1);
    }
    usleep(1000000);
}

$remaining = is_file($queueFile) ? count($users) : -1;
if ($remaining === 0 && is_file($infoFile) &&
    hash('sha256', (string) file_get_contents($infoFile)) === $campaignHash) {
    @unlink($queueFile);
    @unlink($infoFile);
    telegram('sendMessage', [
        'chat_id' => $admin,
        'text' => "✅ ارسال همگانی پایان یافت.\n" .
            "در آخرین نوبت: ارسال موفق {$success}، ناموفق دائمی {$skipped}."
    ]);
} elseif ($remaining > 0 && is_file($infoFile) && isset($info['id_message'])) {
    // Status failures must not block processing.
    telegram('editMessageText', [
        'chat_id' => $admin,
        'message_id' => $info['id_message'],
        'text' => "📨 ارسال همگانی در حال پردازش است.\nباقی‌مانده: {$remaining}\n" .
            "آخرین نوبت: موفق {$success}، غیرقابل‌ارسال {$skipped}",
        'reply_markup' => json_encode(['inline_keyboard' => [[
            ['text' => 'لغو عملیات', 'callback_data' => 'cancel_sendmessage']
        ]]], JSON_UNESCAPED_UNICODE)
    ]);
}
bcLog("RUN initial=$initial sent=$success skipped=$skipped retry=$retry remaining=$remaining");
