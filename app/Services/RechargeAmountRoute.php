<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RechargeAmountRoute
{
    public static function ensureTables(): void
    {
        if (! Schema::hasTable('denomination_wize_switch')) {
            Schema::create('denomination_wize_switch', function ($table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->default(1);
                $table->unsignedBigInteger('service_id');
                $table->unsignedBigInteger('provider_id');
                $table->unsignedBigInteger('api_id');
                $table->string('amounts', 1000);
                $table->unsignedTinyInteger('status')->default(1);
                $table->timestamps();
                $table->index(['provider_id', 'status']);
            });
        }
        if (! Schema::hasTable('amount_range_switch')) {
            Schema::create('amount_range_switch', function ($table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->default(1);
                $table->unsignedBigInteger('service_id');
                $table->unsignedBigInteger('provider_id');
                $table->unsignedBigInteger('api_id');
                $table->decimal('from_amount', 12, 2);
                $table->decimal('to_amount', 12, 2);
                $table->unsignedTinyInteger('status')->default(1);
                $table->timestamps();
                $table->index(['provider_id', 'status']);
            });
        }
    }

    public static function apiId(int $providerId, float $amount): int
    {
        if ($providerId <= 0 || $amount <= 0) {
            return 0;
        }
        try {
            if (Schema::hasTable('denomination_wize_switch')) {
                $rows = DB::table('denomination_wize_switch')
                    ->where('provider_id', $providerId)
                    ->where('status', 1)
                    ->orderByDesc('id')
                    ->get(['id', 'api_id', 'amounts']);
                $picked = self::denominationApi(self::rowsToArray($rows), $amount);
                if ($picked > 0) {
                    return $picked;
                }
            }
            if (Schema::hasTable('amount_range_switch')) {
                $rows = DB::table('amount_range_switch')
                    ->where('provider_id', $providerId)
                    ->where('status', 1)
                    ->orderByDesc('id')
                    ->get(['id', 'api_id', 'from_amount', 'to_amount']);
                return self::rangeApi(self::rowsToArray($rows), $amount);
            }
        } catch (\Throwable $e) {
            return 0;
        }

        return 0;
    }

    /**
     * Newest exact pack wins.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public static function denominationApi(array $rows, float $amount): int
    {
        usort($rows, function ($a, $b) {
            return ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0));
        });
        foreach ($rows as $row) {
            if ((int) ($row['status'] ?? 1) !== 1) {
                continue;
            }
            foreach (self::amountTokens((string) ($row['amounts'] ?? '')) as $token) {
                if (self::sameAmount($amount, $token)) {
                    return (int) ($row['api_id'] ?? 0);
                }
            }
        }

        return 0;
    }

    /**
     * Narrowest matching range wins. A newer row wins when the width is the same.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public static function rangeApi(array $rows, float $amount): int
    {
        $hits = [];
        foreach ($rows as $row) {
            if ((int) ($row['status'] ?? 1) !== 1) {
                continue;
            }
            $from = (float) ($row['from_amount'] ?? 0);
            $to = (float) ($row['to_amount'] ?? 0);
            if ($from <= 0 || $to < $from) {
                continue;
            }
            if ($amount + 0.001 < $from || $amount - 0.001 > $to) {
                continue;
            }
            $hits[] = $row + ['_span' => $to - $from];
        }
        if ($hits === []) {
            return 0;
        }
        usort($hits, function ($a, $b) {
            $span = ($a['_span'] <=> $b['_span']);
            if ($span !== 0) {
                return $span;
            }

            return ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0));
        });

        return (int) ($hits[0]['api_id'] ?? 0);
    }

    public static function sharesDenomination(string $left, string $right): bool
    {
        $rightTokens = self::amountTokens($right);
        foreach (self::amountTokens($left) as $token) {
            foreach ($rightTokens as $other) {
                if (self::sameAmount($token, $other)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function rangesOverlap(float $from, float $to, float $otherFrom, float $otherTo): bool
    {
        return $from <= $otherTo + 0.001 && $otherFrom <= $to + 0.001;
    }

    /**
     * @return array<int, float>
     */
    public static function amountTokens(string $amounts): array
    {
        $out = [];
        foreach (preg_split('/\s*,\s*/', trim($amounts)) ?: [] as $part) {
            $part = trim((string) $part);
            if ($part === '' || ! is_numeric($part)) {
                continue;
            }
            $value = (float) $part;
            if ($value > 0) {
                $out[] = $value;
            }
        }

        return $out;
    }

    public static function sameAmount(float $left, float $right): bool
    {
        return abs($left - $right) < 0.001;
    }

    /**
     * @param  iterable<mixed>  $rows
     * @return array<int, array<string, mixed>>
     */
    private static function rowsToArray(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[] = (array) $row;
        }

        return $out;
    }
}
