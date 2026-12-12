<?php
// Operational counters only. No chat identifiers, tokens, payloads, error text or URLs.
final class TransportHealth
{
    private const EVENTS = ['accepted','duplicate','busy','fatal','api_ok','rate_limit','rejected','transport'];
    private const PATH = __DIR__.'/../storage/transport_health.json';

    public static function read(string $path=self::PATH): array
    {
        if (!is_file($path) || is_link($path) || filesize($path)>262144) return [];
        $value = json_decode((string)@file_get_contents($path),true);
        return is_array($value) ? $value : [];
    }

    public static function add(string $event, int $delay=0, string $path=self::PATH, ?int $now=null): void
    {
        if (!in_array($event,self::EVENTS,true) || is_link($path.'.lock')) return;
        $now ??= time();
        $lock = @fopen($path.'.lock','c');
        if (!$lock) return;
        $tmp = $path.'.tmp';
        try {
            if (!flock($lock,LOCK_EX)) return;
            clearstatcache(true,$path);
            $state = self::read($path);
            $hour = intdiv($now,3600);
            $hours = (array)($state['hours'] ?? []);
            foreach ($hours as $key=>$v) if ($key <= $hour-168 || $key > $hour || !is_array($v)) unset($hours[$key]);
            $hours[$hour][$event] = 1+(int)($hours[$hour][$event] ?? 0);
            $until = max((int)($state['until'] ?? 0), $delay>0 ? $now+$delay : 0);
            $json = json_encode(['hours'=>$hours,'until'=>$until,'updated_at'=>$now]);
            if (is_link($tmp) || !$json || @file_put_contents($tmp,$json)!==strlen($json)) return;
            @chmod($tmp,0600);
            @rename($tmp,$path);
        } catch (Throwable $e) {
            // Diagnostics must not change settlement or trigger another transport operation.
        } finally {
            fclose($lock);
        }
    }

    public static function totals(array $state, int $now, int $hours): array
    {
        $totals = array_fill_keys(self::EVENTS,0);
        foreach (($state['hours'] ?? []) as $hour=>$values) {
            $age = intdiv($now,3600)-(int)$hour;
            if ($age<0 || $age>=$hours || !is_array($values)) continue;
            foreach ($totals as $key=>$value) $totals[$key] += max(0,(int)($values[$key] ?? 0));
        }
        return $totals;
    }

    public static function backgroundDelay(): int
    {
        $state = self::read();
        return max(0,(int)($state['until'] ?? 0)-time());
    }
}
