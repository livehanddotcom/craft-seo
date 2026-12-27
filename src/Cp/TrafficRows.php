<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use DateTime;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TrafficRows
{
    public static function utc(DateTime $time): string
    {
        return (clone $time)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private const KEYS = [
        'livehandseo_bot_hits' => ['siteId', 'day', 'bot', 'kind', 'statusClass', 'verdict'],
        'livehandseo_bot_pending' => ['siteId', 'day', 'bot', 'kind', 'statusClass', 'ipHash'],
        'livehandseo_bot_checks' => ['ipHash', 'bot'],
        'livehandseo_ai_referrals' => ['siteId', 'day', 'source', 'uriHash'],
        'livehandseo_404s_daily' => ['siteId', 'day'],
    ];

    /** Add to today's row. Nearly always there is one, and that's much less work than an upsert. */
    public static function count(string $table, array $values, array $changes): void
    {
        $row = DB::table($table)->where(array_intersect_key($values, array_flip(self::KEYS[$table])));
        if ($row->update($changes + ['dateUpdated' => now()->utc()]) === 0) {
            self::upsert($table, $values, $changes);
        }
    }

    public static function upsert(string $table, array $values, array $changes): void
    {
        $now = now()->utc();
        DB::table($table)->upsert($values + ['uid' => (string)Str::uuid(), 'dateCreated' => $now, 'dateUpdated' => $now],
            self::KEYS[$table], $changes + ['dateUpdated' => $now]);
    }

    /** The table named: in PostgreSQL's ON CONFLICT … DO UPDATE a bare column is ambiguous. */
    public static function add(string $table, int $amount, string $column = 'hits'): \Illuminate\Contracts\Database\Query\Expression
    {
        return DB::raw(DB::connection()->getQueryGrammar()->wrap("$table.$column").' + '.$amount);
    }

    /** Only let a newer pending hit replace the latest path and time. */
    public static function latest(string $column): \Illuminate\Contracts\Database\Query\Expression
    {
        $db = DB::connection();
        $wrap = $db->getQueryGrammar()->wrap(...);
        $incoming = fn (string $name) => $db->isMysql() ? 'VALUES('.$wrap($name).')' : 'excluded.'.$wrap($name);
        $stored = fn (string $name) => $wrap('livehandseo_bot_hits.'.$name);

        return DB::raw('CASE WHEN '.$stored('lastSeenAt').' < '.$incoming('lastSeenAt')
            .' THEN '.$incoming($column).' ELSE '.$stored($column).' END');
    }
}
