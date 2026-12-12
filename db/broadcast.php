<?php
/**
 * Recipient lists are immutable JSON Lines. The cursor and in-flight marker are
 * committed under a short lock. Only the dispatcher lock spans Telegram calls.
 */
final class BroadcastSpool
{
    private string $dir;
    private const MAX_ACTIVE = 8;
    private const TYPES = ['sendmessage', 'xdaynotmessage', 'forwardmessage', 'unpinmessage'];
    private const BUTTONS = ['none', 'start', 'buy', 'usertestbtn', 'helpbtn', 'affiliatesbtn', 'addbalance'];

    public function __construct(private string $root)
    {
        $this->dir = $root . '/storage/.broadcast';
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new RuntimeException('Cannot initialize broadcast storage');
        }
    }

    private static function validId($id): bool
    {
        return (is_string($id) || is_int($id)) && preg_match('/^[1-9][0-9]{0,18}$/D', (string) $id);
    }

    private static function key($admin, $message): string
    {
        if (!self::validId($admin) || !self::validId($message)) {
            throw new InvalidArgumentException('Invalid broadcast identifiers');
        }
        return hash('sha256', $admin . '/' . $message);
    }

    public static function cancelKeyboard(array $lang): string
    {
        return json_encode(['inline_keyboard' => [[[
            'text' => $lang['keyboard']['cancelOperation'], 'callback_data' => 'cancel_sendmessage',
        ]]]], JSON_THROW_ON_ERROR);
    }

    public static function audience(PDO $pdo, array $data): Generator
    {
        $type = $data['typeservice'] ?? '';
        $where = ["COALESCE(u.bottype,'') IN ('','0')"];
        $params = [];
        if ($type !== 'unpinmessage') {
            $agent = $data['agent'] ?? '';
            $audience = $data['typeusermessage'] ?? '';
            if (!in_array($agent, ['all', 'f', 'n', 'n2'], true)
                || !in_array($audience, ['all', 'customer', 'nonecustomer'], true)) {
                throw new InvalidArgumentException('Invalid broadcast audience');
            }
            $where[] = "u.User_Status = 'Active'";
            if ($agent !== 'all') {
                $where[] = 'u.agent = ?';
                $params[] = $agent;
            }
            if ($type === 'xdaynotmessage') {
                $days = $data['daynoyuse'] ?? null;
                if (!is_scalar($days) || !preg_match('/^[0-9]{1,5}$/D', (string) $days)) {
                    throw new InvalidArgumentException('Invalid inactivity days');
                }
                $where[] = 'u.last_message_time < ?';
                $params[] = time() - (int)$days * 86400;
            }
            if ($audience !== 'all') {
                $has = "EXISTS (SELECT 1 FROM invoice i WHERE i.id_user=u.id AND COALESCE(i.bottype,'')=''";
                if ($audience === 'customer' && ($data['selectpanel'] ?? 'all') !== 'all') {
                    $panel = $pdo->prepare('SELECT name_panel FROM marzban_panel WHERE code_panel = ? LIMIT 2');
                    $panel->execute([$data['selectpanel']]);
                    $names = $panel->fetchAll(PDO::FETCH_COLUMN);
                    if (count($names) !== 1 || !$names[0]) {
                        throw new InvalidArgumentException('Ambiguous broadcast panel');
                    }
                    $has .= ' AND i.Service_location = ?';
                    $params[] = $names[0];
                }
                $where[] = ($audience === 'nonecustomer' ? 'NOT ' : '') . $has . ')';
            }
        }
        $query = $pdo->prepare('SELECT u.id FROM user u WHERE ' . implode(' AND ', $where) . ' ORDER BY u.id');
        $query->execute($params);
        while (($id = $query->fetchColumn()) !== false) {
            yield $id;
        }
    }

    private function locked(callable $work)
    {
        $lock = fopen($this->dir . '/state.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Broadcast lock unavailable');
        try {
            $path = $this->dir . '/state.json';
            $state = is_file($path) ? self::read($path) : ['version' => 1, 'jobs' => [], 'until' => 0];
            if (($state['version'] ?? 0) !== 1 || !is_array($state['jobs'] ?? null) || !is_int($state['until'] ?? null)) {
                throw new RuntimeException('Unreadable broadcast state');
            }
            foreach ($state['jobs'] as $key => $job) {
                if ($key !== self::key($job['admin'], $job['messageId'])) {
                    throw new RuntimeException('Broadcast identity mismatch');
                }
            }
            $before = $state;
            $result = $work($state);
            if ($state !== $before) {
                $this->write('state', $state);
                foreach (array_diff_key($before['jobs'], $state['jobs']) as $key => $_) {
                    $path = $this->dir . '/' . $key . '.ids.json';
                    if (is_file($path)) unlink($path);
                }
            }
            return $result;
        } finally {
            fclose($lock);
        }
    }

    private static function read(string $path): array
    {
        return json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    }

    private function atomic(string $name, callable $produce): void
    {
        $path = $this->dir . '/' . $name . '.json';
        $temporary = $this->dir . '/.writing.json';
        $file = fopen($temporary, 'wb');
        if (!$file) throw new RuntimeException('Cannot create broadcast file');
        try {
            if (!chmod($temporary, 0600)) throw new RuntimeException('Cannot protect broadcast file');
            $produce($file);
            if (!fflush($file) || (function_exists('fsync') && !fsync($file))) {
                throw new RuntimeException('Cannot flush broadcast file');
            }
        } finally {
            fclose($file);
        }
        if (!rename($temporary, $path)) throw new RuntimeException('Cannot commit broadcast file');
    }

    private static function line($file, array $data): void
    {
        $line = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
        if (fwrite($file, $line) !== strlen($line)) throw new RuntimeException('Incomplete broadcast write');
    }

    private function write(string $name, array $data): void
    {
        $this->atomic($name, static fn($file) => self::line($file, $data));
    }

    private function insert(array &$state, array $info, iterable $recipients): bool
    {
        $key = self::key($info['id_admin'] ?? null, $info['id_message'] ?? null);
        if (isset($state['jobs'][$key]) || is_file($this->dir . '/' . $key . '.done.json')
            || count($state['jobs']) >= self::MAX_ACTIVE) {
            return false;
        }
        $type = $info['type'] ?? '';
        $button = $info['btnmessage'] ?? 'none';
        $pin = $info['pingmessage'] ?? 'no';
        $message = $info['message'] ?? '';
        if (!in_array($type, self::TYPES, true) || !in_array($button, self::BUTTONS, true)
            || !in_array($pin, ['no', 'yes'], true)
            || ($type === 'forwardmessage' && !self::validId($message))
            || (in_array($type, ['sendmessage', 'xdaynotmessage'], true)
                && (!is_string($message) || trim($message) === ''))) {
            throw new InvalidArgumentException('Invalid broadcast content');
        }
        $count = 0;
        $this->atomic($key . '.ids', static function ($file) use ($recipients, &$count) {
            $seen = [];
            foreach ($recipients as $row) {
                $id = is_array($row) ? ($row['id'] ?? null) : $row;
                if (!self::validId($id)) throw new InvalidArgumentException('Invalid broadcast recipient');
                if (isset($seen[$id])) continue;
                $seen[$id] = true;
                self::line($file, ['id' => (string)$id]);
                ++$count;
            }
        });
        $state['jobs'][$key] = [
            'admin' => $info['id_admin'], 'messageId' => $info['id_message'],
            'type' => $type, 'button' => $button, 'message' => $message, 'pin' => $pin === 'yes',
            'remaining' => $count, 'offset' => 0, 'next' => 0, 'recipient' => null,
            'part' => 0, 'pinId' => null, 'flight' => null, 'cancelled' => false,
            'done' => 0, 'failed' => 0, 'held' => 0, 'reported' => 0,
        ];
        return true;
    }

    public function enqueue(array $info, iterable $recipients): bool
    {
        return $this->locked(function (&$state) use ($info, $recipients) {
            return $this->insert($state, $info, $recipients);
        });
    }

    public function busy(): bool
    {
        return $this->locked(static fn($state) => count($state['jobs']) >= self::MAX_ACTIVE);
    }

    /** Commit the exact legacy remainder before retiring the old consumer's input. */
    public function migrate(): void
    {
        $users = $this->root . '/cronbot/users.json';
        $info = $this->root . '/cronbot/info';
        if (!is_file($users) && !is_file($info)) return;
        $this->locked(function (&$state) use ($users, $info) {
            clearstatcache();
            if (!is_file($users) && !is_file($info)) return;
            if (!is_file($info)) throw new RuntimeException('Legacy broadcast missing metadata');
            $old = self::read($info);
            $key = self::key($old['id_admin'] ?? null, $old['id_message'] ?? null);
            if (!isset($state['jobs'][$key]) && !is_file($this->dir . '/' . $key . '.done.json')) {
                if (!is_file($users)) throw new RuntimeException('Legacy broadcast missing recipients');
                if (!$this->insert($state, $old, self::read($users))) return;
                $this->write('state', $state);
            }
            // A crash between unlinks is safe: the campaign identity is durable.
            if (is_file($users) && !unlink($users)) throw new RuntimeException('Legacy queue not retired');
            if (!unlink($info)) throw new RuntimeException('Legacy metadata not retired');
        });
    }

    private function retire(array &$state, string $key, array $job): void
    {
        // Keep only a replay guard and totals. No recipients or message text.
        $this->write($key . '.done', array_intersect_key($job, array_flip(['done', 'failed', 'held', 'cancelled'])));
        unset($state['jobs'][$key]);
    }

    public function cancel($admin, $message): bool
    {
        $this->migrate();
        $key = self::key($admin, $message);
        return $this->locked(function (&$state) use ($key) {
            if (!isset($state['jobs'][$key])) return false;
            $job = $state['jobs'][$key];
            $job['cancelled'] = true;
            if ($job['flight'] === null) {
                $this->retire($state, $key, $job);
            } else {
                $state['jobs'][$key] = $job;
            }
            return true;
        });
    }

    private function completeRecipient(array &$job, string $counter): void
    {
        ++$job[$counter];
        --$job['remaining'];
        $job['offset'] = $job['next'];
        $job['recipient'] = null;
        $job['part'] = 0;
        $job['pinId'] = null;
    }

    private function hold(string $key, array &$job): void
    {
        $this->write($key . '-review-' . $job['offset'], [
            'recipient' => $job['recipient'], 'operation' => $job['flight'], 'type' => $job['type'],
            'part' => $job['part'], 'pinId' => $job['pinId'], 'time' => time(),
        ]);
        $this->completeRecipient($job, 'held');
        error_log('[broadcast] Uncertain delivery held for review');
    }

    private static function button(string $button, array $lang): ?string
    {
        if ($button === 'none') return null;
        $label = match ($button) {
            'start' => $lang['keyboard']['start'],
            'buy' => $lang['textbot']['sell'],
            'usertestbtn' => $lang['textbot']['userTest'],
            'helpbtn' => $lang['textbot']['help'],
            'affiliatesbtn' => $lang['textbot']['affiliates'],
            'addbalance' => $lang['textbot']['addBalance'],
        };
        return json_encode(['inline_keyboard' => [[[
            'text' => $label, 'callback_data' => $button === 'addbalance' ? 'Add_Balance' : $button,
        ]]]], JSON_THROW_ON_ERROR);
    }

    private function request(string $key, array &$job, array $lang): array
    {
        $bulk = $lang['Admin']['messageBulk'];
        $processed = $job['done'] + $job['failed'] + $job['held'];
        if ($job['remaining'] === 0 || $processed - $job['reported'] >= 20) {
            $final = $job['remaining'] === 0;
            $job['flight'] = $final ? 'finish' : 'progress';
            $text = $final ? $bulk['done'] : sprintf($bulk['progress'], $job['remaining']);
            if ($final && ($job['held'] || $job['failed'])) {
                $text = sprintf("موفق %d\nناموفق %d\nنیازمند بررسی %d", $job['done'], $job['failed'], $job['held']);
            }
            return ['editMessageText', [
                'chat_id' => $job['admin'], 'message_id' => $job['messageId'], 'text' => $text,
                'reply_markup' => $final ? '{"inline_keyboard":[]}' : self::cancelKeyboard($lang),
            ]];
        }
        if ($job['recipient'] === null) {
            $file = fopen($this->dir . '/' . $key . '.ids.json', 'rb');
            if (!$file) throw new RuntimeException('Broadcast recipient list missing');
            try {
                if (fseek($file, $job['offset']) !== 0 || ($line = fgets($file, 128)) === false) {
                    throw new RuntimeException('Incomplete broadcast recipient list');
                }
                $job['recipient'] = json_decode($line, true, 4, JSON_THROW_ON_ERROR)['id'] ?? null;
                $job['next'] = ftell($file);
                if (!self::validId($job['recipient']) || $job['next'] <= $job['offset']) {
                    throw new RuntimeException('Invalid broadcast cursor');
                }
            } finally {
                fclose($file);
            }
        }
        $target = ['chat_id' => $job['recipient']];
        if ($job['pinId'] !== null) {
            $job['flight'] = 'pin';
            return ['pinChatMessage', $target + ['message_id' => $job['pinId']]];
        }
        if ($job['type'] === 'unpinmessage') {
            $job['flight'] = 'unpin';
            return ['unpinAllChatMessages', $target];
        }
        $job['flight'] = 'send';
        if ($job['type'] === 'forwardmessage') {
            return ['forwardMessage', $target + ['from_chat_id' => $job['admin'], 'message_id' => $job['message']]];
        }
        $parts = splitTelegramText($job['message']);
        $last = $job['part'] === count($parts) - 1;
        if (!$last) $job['flight'] = 'part';
        return ['sendMessage', $target + [
            'text' => $parts[$job['part']], 'parse_mode' => 'HTML',
            'reply_markup' => $last ? self::button($job['button'], $lang) : null,
        ]];
    }

    private function claim(array $lang): ?array
    {
        return $this->locked(function (&$state) use ($lang) {
            foreach ($state['jobs'] as $key => $job) {
                if (is_file($this->dir . '/' . $key . '.done.json')) {
                    unset($state['jobs'][$key]);
                    continue;
                }
                // The worker lock proves a previous in-flight request lost
                // its acknowledgement. Never resend its message or pin.
                if ($job['flight'] !== null) {
                    if ($job['flight'] === 'finish') {
                        $this->retire($state, $key, $job);
                        continue;
                    }
                    if ($job['flight'] === 'progress') {
                        $job['reported'] = $job['done'] + $job['failed'] + $job['held'];
                    } else {
                        $this->hold($key, $job);
                    }
                    $job['flight'] = null;
                    $state['jobs'][$key] = $job;
                }
                if ($job['cancelled']) {
                    $this->retire($state, $key, $job);
                    continue;
                }
                if ($state['until'] > time()) return null;
                [$method, $payload] = $this->request($key, $job, $lang);
                // Reinsert at the tail: competing campaigns share each turn.
                unset($state['jobs'][$key]);
                $state['jobs'][$key] = $job;
                return [$key, $method, $payload];
            }
            return null;
        });
    }

    private function finish(string $key, mixed $result): void
    {
        $this->locked(function (&$state) use ($key, $result) {
            $job = $state['jobs'][$key];
            $operation = $job['flight'];
            $ok = is_array($result) && ($result['ok'] ?? null) === true;
            $code = is_array($result) && ($result['ok'] ?? null) === false
                ? ($result['error_code'] ?? null) : null;
            $sentId = $ok ? ($result['result']['message_id'] ?? null) : null;
            if ($code === 429) {
                $delay = $result['parameters']['retry_after'] ?? null;
                $state['until'] = time() + (is_int($delay) && $delay > 0 ? $delay : 60);
                // Only an explicit rate-limit rejection can retry this operation.
            } elseif ($operation === 'finish') {
                $this->retire($state, $key, $job);
                return;
            } elseif ($operation === 'progress') {
                $job['reported'] = $job['done'] + $job['failed'] + $job['held'];
            } elseif ($ok && (in_array($operation, ['pin', 'unpin'], true) || self::validId($sentId))) {
                if ($operation === 'part') {
                    ++$job['part'];
                } elseif ($operation === 'send' && $job['pin']) {
                    $job['pinId'] = $sentId;
                } else {
                    $this->completeRecipient($job, 'done');
                }
            } elseif (in_array($code, [400, 403], true) && !empty($result['description'])
                && $result['description'] !== 'Invalid response received from Telegram.') {
                $this->completeRecipient($job, 'failed');
            } else {
                $this->hold($key, $job);
                // Avoid running through the audience during a transport outage.
                $state['until'] = time() + 60;
            }
            $job['flight'] = null;
            if ($job['cancelled']) {
                $this->retire($state, $key, $job);
            } else {
                $state['jobs'][$key] = $job;
            }
        });
    }

    public function dispatch(callable $telegram, array $lang, int $limit = 20, float $budget = 8): int
    {
        $lock = fopen($this->dir . '/dispatcher.lock', 'c');
        if (!$lock) throw new RuntimeException('Cannot open broadcast worker lock');
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) return 0;
            $deadline = hrtime(true) + min(8, $budget) * 1e9;
            $this->migrate();
            $sent = 0;
            while ($sent < min($limit, 20) && hrtime(true) < $deadline) {
                $request = $this->claim($lang);
                if (!$request) break;
                [$key, $method, $payload] = $request;
                try {
                    $response = $telegram($method, $payload);
                } catch (Throwable $error) {
                    $response = null;
                }
                $this->finish($key, $response);
                if (($response['deferred'] ?? false) === true && ($response['error_code'] ?? null) === 429) break;
                ++$sent;
            }
            return $sent;
        } finally {
            fclose($lock);
        }
    }
}
