<?php

namespace MUCRM\engine\date_time;

use DateTime;
use Exception;
use JsonSerializable;
use MUCRM\engine\support\translator;

/**
 * Date and time with short methods to add, subtract, compare and format.
 *
 *   time::now()->add_days(7)->to_br();   // '31/12/2026 18:30:00'
 *
 * The add_*, sub_*, start_of_* and end_of_* methods change this same object and return it, so
 * the calls can be chained. To keep the original date, use clone first.
 *
 * @method self modify(string $modifier)
 */
class time extends DateTime implements JsonSerializable
{
    /**
     * The current date and time.
     *
     * @param mixed $timezone Time zone (optional).
     */
    public static function now($timezone = null): self
    {
        return new static('now', $timezone);
    }

    /**
     * Builds a date from a text (e.g. a value read from the database) or from another DateTime.
     *
     * @param mixed $time     Text or DateTime.
     * @param mixed $timezone Time zone (optional; a DateTime keeps its own).
     * @return self|null null when the value is null or is not a valid date.
     */
    public static function parse($time, $timezone = null): ?self
    {
        if (is_null($time)) {
            return null;
        }

        try {
            return ($time instanceof DateTime)
                ? new static($time->format('Y-m-d\TH:i:s'), $time->getTimezone())
                : new static($time, $timezone);
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Adds days to this date.
     */
    public function add_days(int $days): self
    {
        $this->modify("+{$days} days");

        return $this;
    }

    /**
     * Subtracts days from this date.
     */
    public function sub_days(int $days): self
    {
        $this->modify("-{$days} days");

        return $this;
    }

    /**
     * Adds months to this date. A day that does not exist in the new month moves to the next one
     * (January 31 + 1 month = March 3).
     */
    public function add_months(int $months): self
    {
        $this->modify("+{$months} months");

        return $this;
    }

    /**
     * Subtracts months from this date. A day that does not exist in the new month moves to the next one
     * (March 31 - 1 month = March 3).
     */
    public function sub_months(int $months): self
    {
        $this->modify("-{$months} months");

        return $this;
    }

    /**
     * Adds years to this date.
     */
    public function add_years(int $years): self
    {
        $this->modify("+{$years} years");

        return $this;
    }

    /**
     * Subtracts years from this date.
     */
    public function sub_years(int $years): self
    {
        $this->modify("-{$years} years");

        return $this;
    }

    /**
     * Adds hours to this date.
     */
    public function add_hours(int $hours): self
    {
        $this->modify("+{$hours} hours");

        return $this;
    }

    /**
     * Subtracts hours from this date.
     */
    public function sub_hours(int $hours): self
    {
        $this->modify("-{$hours} hours");

        return $this;
    }

    /**
     * Adds minutes to this date.
     */
    public function add_minutes(int $minutes): self
    {
        $this->modify("+{$minutes} minutes");

        return $this;
    }

    /**
     * Subtracts minutes from this date.
     */
    public function sub_minutes(int $minutes): self
    {
        $this->modify("-{$minutes} minutes");

        return $this;
    }

    /**
     * Moves this date to the start of the day (00:00:00).
     */
    public function start_of_day(): self
    {
        $this->setTime(0, 0, 0);

        return $this;
    }

    /**
     * Moves this date to the end of the day (23:59:59).
     */
    public function end_of_day(): self
    {
        $this->setTime(23, 59, 59);

        return $this;
    }

    /**
     * Moves this date to the start of the week (Monday, 00:00:00).
     */
    public function start_of_week(): self
    {
        $this->modify('monday this week')->start_of_day();

        return $this;
    }

    /**
     * Moves this date to the end of the week (Sunday, 23:59:59).
     */
    public function end_of_week(): self
    {
        $this->modify('sunday this week')->end_of_day();

        return $this;
    }

    /**
     * Moves this date to the first day of the month (00:00:00).
     */
    public function start_of_month(): self
    {
        $this->modify('first day of this month')->start_of_day();

        return $this;
    }

    /**
     * Moves this date to the last day of the month (23:59:59).
     */
    public function end_of_month(): self
    {
        $this->modify('last day of this month')->end_of_day();

        return $this;
    }

    /**
     * Is this date between the two dates? A date equal to one of them counts.
     *
     * @param mixed $start First date (text or DateTime).
     * @param mixed $end   Last date (text or DateTime).
     */
    public function is_between($start, $end): bool
    {
        $start = static::parse($start);
        $end   = static::parse($end);

        return $this >= $start && $this <= $end;
    }

    /**
     * Is this date before now?
     */
    public function is_past(): bool
    {
        return $this < new DateTime();
    }

    /**
     * Is this date after now?
     */
    public function is_future(): bool
    {
        return $this > new DateTime();
    }

    /**
     * Is this date today (at any time of the day)?
     */
    public function is_today(): bool
    {
        return $this->format('Y-m-d') === (new DateTime())->format('Y-m-d');
    }

    /**
     * The date in the format the database accepts: '2026-12-31T18:30:00'.
     */
    public function to_sql(): string
    {
        return $this->format('Y-m-d\TH:i:s');
    }

    /**
     * Date and time in the Brazilian format: '31/12/2026 18:30:00'.
     */
    public function to_br(): string
    {
        return $this->format('d/m/Y H:i:s');
    }

    /**
     * Only the date, in the Brazilian format: '31/12/2026'.
     */
    public function to_date_br(): string
    {
        return $this->format('d/m/Y');
    }

    /**
     * Only the time: '18:30:00'.
     */
    public function to_time(): string
    {
        return $this->format('H:i:s');
    }

    /**
     * How long until this date, or since it, in words and in the current language (the texts are in
     * lang/{language}/dates.php): "2 days ago", "in 3 hours", "yesterday".
     */
    public function diff_for_humans(): string
    {
        $now       = new DateTime();
        $diff      = $now->diff($this);
        $direction = $this < $now ? 'past' : 'future';

        $units = ['year' => $diff->y, 'month' => $diff->m, 'day' => $diff->d, 'hour' => $diff->h, 'minute' => $diff->i];

        foreach ($units as $unit => $count) {
            if ($count === 0) {
                continue;
            }

            if ($unit === 'day' && $count === 1) {
                return translator::get($direction === 'past' ? 'dates.yesterday' : 'dates.tomorrow');
            }

            return translator::choice("dates.{$direction}.{$unit}", $count);
        }

        return translator::get('dates.now');
    }

    /**
     * Used when the date is printed or joined to a text: the same format as to_sql().
     */
    public function __toString(): string
    {
        return $this->to_sql();
    }

    /**
     * Used by json_encode(): the same format as to_sql().
     */
    public function jsonSerialize(): mixed
    {
        return $this->to_sql();
    }
}
