<?php

namespace MUCRM\Tests\queue;

/**
 * Redis em memória com só o que o redis_queue usa: listas, hashes, zsets, conjuntos e textos.
 * MULTI/EXEC roda cada comando na hora: num processo só, não há com quem disputar.
 */
class fake_redis extends \Redis
{
    /** @var array<string, list<string>> */
    public array $lists = [];

    /** @var array<string, array<string, string>> */
    public array $hashes = [];

    /** @var array<string, array<string, float>> */
    public array $zsets = [];

    /** @var array<string, array<string, true>> */
    public array $sets = [];

    /** @var array<string, string> */
    public array $strings = [];

    public function multi(int $value = \Redis::MULTI): bool|\Redis
    {
        return $this;
    }

    public function exec(): \Redis|array|false
    {
        return [true];
    }

    public function watch(array|string $key, string ...$other_keys): \Redis|bool
    {
        return true;
    }

    public function unwatch(): \Redis|bool
    {
        return true;
    }

    public function clearLastError(): bool
    {
        return true;
    }

    public function getLastError(): ?string
    {
        return null;
    }

    public function get(string $key): mixed
    {
        return $this->strings[$key] ?? false;
    }

    public function expire(string $key, int $timeout, ?string $mode = null): \Redis|bool
    {
        return isset($this->strings[$key]);
    }

    public function sAdd(string $key, mixed $value, mixed ...$other_values): \Redis|int|false
    {
        $this->sets[$key][(string) $value] = true;

        return 1;
    }

    public function sMembers(string $key): \Redis|array|false
    {
        return array_map('strval', array_keys($this->sets[$key] ?? []));
    }

    public function lIndex(string $key, int $index): mixed
    {
        return $this->lists[$key][$index] ?? false;
    }

    /** Só LEFT → RIGHT, o único sentido que o redis_queue usa. */
    public function lMove(string $src, string $dst, string $wherefrom, string $whereto): \Redis|string|false
    {
        $item = $this->lPop($src);

        if (!is_string($item)) {
            return false;
        }

        $this->rPush($dst, $item);

        return $item;
    }

    public function rPush(string $key, mixed ...$elements): \Redis|int|false
    {
        foreach ($elements as $element) {
            $this->lists[$key][] = (string) $element;
        }

        return count($this->lists[$key]);
    }

    public function lPop(string $key, int $count = 0): \Redis|array|string|bool
    {
        if (empty($this->lists[$key])) {
            return false;
        }

        return array_shift($this->lists[$key]);
    }

    public function lRange(string $key, int $start, int $end): \Redis|array|false
    {
        $list = $this->lists[$key] ?? [];

        return array_slice($list, $start, $end < 0 ? null : $end - $start + 1);
    }

    public function lRem(string $key, mixed $value, int $count = 0): \Redis|int|false
    {
        $removed = 0;

        foreach ($this->lists[$key] ?? [] as $index => $item) {
            if ($item === (string) $value && ($count === 0 || $removed < abs($count))) {
                unset($this->lists[$key][$index]);
                $removed++;
            }
        }

        if (isset($this->lists[$key])) {
            $this->lists[$key] = array_values($this->lists[$key]);
        }

        return $removed;
    }

    public function lLen(string $key): \Redis|int|false
    {
        return count($this->lists[$key] ?? []);
    }

    public function del(array|string $key, string ...$other_keys): \Redis|int|false
    {
        $count = 0;

        foreach (array_merge((array) $key, $other_keys) as $name) {
            if (isset($this->lists[$name]) || isset($this->hashes[$name]) || isset($this->zsets[$name]) || isset($this->strings[$name])) {
                $count++;
            }

            unset($this->lists[$name], $this->hashes[$name], $this->zsets[$name], $this->strings[$name]);
        }

        return $count;
    }

    public function keys(string $pattern)
    {
        $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/';

        return array_values(array_filter(
            array_keys($this->lists + $this->hashes + $this->zsets),
            static fn (string $key): bool => (bool) preg_match($regex, $key)
        ));
    }

    public function hSet(string $key, mixed ...$fields_and_vals): \Redis|int|false
    {
        $this->hashes[$key][(string) $fields_and_vals[0]] = (string) $fields_and_vals[1];

        return 1;
    }

    public function hGet(string $key, string $member): mixed
    {
        return $this->hashes[$key][$member] ?? false;
    }

    public function hDel(string $key, string $field, string ...$other_fields): \Redis|int|false
    {
        $count = 0;

        foreach ([$field, ...$other_fields] as $name) {
            if (isset($this->hashes[$key][$name])) {
                unset($this->hashes[$key][$name]);
                $count++;
            }
        }

        return $count;
    }

    public function zAdd(string $key, array|float $score_or_options, mixed ...$more_scores_and_mems): \Redis|int|float|false
    {
        $this->zsets[$key][(string) $more_scores_and_mems[0]] = (float) $score_or_options;

        return 1;
    }

    public function zRem(mixed $key, mixed $member, mixed ...$other_members): \Redis|int|false
    {
        $count = 0;

        foreach ([$member, ...$other_members] as $name) {
            if (isset($this->zsets[$key][(string) $name])) {
                unset($this->zsets[$key][(string) $name]);
                $count++;
            }
        }

        return $count;
    }

    public function zScore(string $key, mixed $member): \Redis|float|false
    {
        return $this->zsets[$key][(string) $member] ?? false;
    }

    public function zCard(string $key): \Redis|int|false
    {
        return count($this->zsets[$key] ?? []);
    }

    public function zCount(string $key, int|string $start, int|string $end): \Redis|int|false
    {
        return count($this->zRangeByScore($key, (string) $start, (string) $end));
    }

    public function hLen(string $key): \Redis|int|false
    {
        return count($this->hashes[$key] ?? []);
    }

    public function zRangeByScore(string $key, string $start, string $end, array $options = []): \Redis|array|false
    {
        $max = $end === '+inf' ? INF : (float) $end;
        $min = $start === '-inf' ? -INF : (float) $start;

        $members = array_filter($this->zsets[$key] ?? [], static fn (float $score): bool => $score >= $min && $score <= $max);
        asort($members);

        return array_map('strval', array_keys($members));
    }

    public function set(string $key, mixed $value, mixed $options = null): \Redis|string|bool
    {
        if (is_array($options) && in_array('nx', $options, true) && isset($this->strings[$key])) {
            return false;
        }

        $this->strings[$key] = (string) $value;

        return true;
    }
}
