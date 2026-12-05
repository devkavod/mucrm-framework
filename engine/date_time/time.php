<?php

namespace MUCRM\engine\date_time;

use DateTime;
use Exception;
use JsonSerializable;

/**
 * @method self modify(string $modifier)
 * @method bool before($date)
 * @method bool after($date)
 */
class time extends DateTime implements JsonSerializable
{
    /**
     * Cria uma instância com o tempo atual.
     * @param mixed $timezone Timezone opcional.
     * @return self Instância de Time com o tempo atual.
     */
    public static function now($timezone = null): self
    {
        return new static('now', $timezone);
    }

    /**
     * Cria uma instância a partir de uma string (ex: do SQL Server).
     * @param mixed $time String para parsear.
     * @param mixed $timezone Timezone opcional.
     * @return self Instância de Time parseada.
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
     * Adiciona dias à data atual.
     * @param int $days Número de dias para adicionar.
     * @return self Instância de Time com os dias adicionados.
     */
    public function add_days(int $days): self
    {
        $this->modify("+{$days} days");

        return $this;
    }

    /**
     * Subtrai dias da data atual.
     * @param int $days Número de dias para subtrair.
     * @return self Instância de Time com os dias subtraídos.
     */
    public function sub_days(int $days): self
    {
        $this->modify("-{$days} days");

        return $this;
    }

    /**
     * Adiciona meses à data atual.
     * @param int $months Número de meses para adicionar.
     * @return self Instância de Time com os meses adicionados.
     */
    public function add_months(int $months): self
    {
        $this->modify("+{$months} months");

        return $this;
    }

    /**
     * Subtrai meses da data atual.
     * @param int $months Número de meses para subtrair.
     * @return self Instância de Time com os meses subtraídos.
     */
    public function sub_months(int $months): self
    {
        $this->modify("-{$months} months");

        return $this;
    }

    /**
     * Adiciona anos à data atual.
     * @param int $years Número de anos para adicionar.
     * @return self Instância de Time com os anos adicionados.
     */
    public function add_years(int $years): self
    {
        $this->modify("+{$years} years");

        return $this;
    }

    /**
     * Subtrai anos da data atual.
     * @param int $years Número de anos para subtrair.
     * @return self Instância de Time com os anos subtraídos.
     */
    public function sub_years(int $years): self
    {
        $this->modify("-{$years} years");

        return $this;
    }

    /**
     * Adiciona horas à data atual.
     * @param int $hours Número de horas para adicionar.
     * @return self Instância de Time com as horas adicionadas.
     */
    public function add_hours(int $hours): self
    {
        $this->modify("+{$hours} hours");

        return $this;
    }

    /**
     * Subtrai horas da data atual.
     * @param int $hours Número de horas para subtrair.
     * @return self Instância de Time com as horas subtraídas.
     */
    public function sub_hours(int $hours): self
    {
        $this->modify("-{$hours} hours");

        return $this;
    }

    /**
     * Adiciona minutos à data atual.
     * @param int $minutes Número de minutos para adicionar.
     * @return self Instância de Time com os minutos adicionados.
     */
    public function add_minutes(int $minutes): self
    {
        $this->modify("+{$minutes} minutes");

        return $this;
    }

    /**
     * Subtrai minutos da data atual.
     * @param int $minutes Número de minutos para subtrair.
     * @return self Instância de Time com os minutos subtraídos.
     */
    public function sub_minutes(int $minutes): self
    {
        $this->modify("-{$minutes} minutes");

        return $this;
    }

    /**
     * Define a data para o início do dia (00:00:00).
     * @return self Instância de Time no início do dia.
     */
    public function start_of_day(): self
    {
        $this->setTime(0, 0, 0);

        return $this;
    }

    /**
     * Define a data para o final do dia (23:59:59).
     * @return self Instância de Time no final do dia.
     */
    public function end_of_day(): self
    {
        $this->setTime(23, 59, 59);

        return $this;
    }

    /**
     * Define a data para o início da semana (segunda-feira 00:00:00).
     * @return self Instância de Time no início da semana.
     */
    public function start_of_week(): self
    {
        $this->modify('monday this week')->start_of_day();

        return $this;
    }

    /**
     * Define a data para o final da semana (domingo 23:59:59).
     * @return self Instância de Time no final da semana.
     */
    public function end_of_week(): self
    {
        $this->modify('sunday this week')->end_of_day();

        return $this;
    }

    /**
     * Define a data para o início do mês (primeiro dia 00:00:00).
     * @return self Instância de Time no início do mês.
     */
    public function start_of_month(): self
    {
        $this->modify('first day of this month')->start_of_day();

        return $this;
    }

    /**
     * Define a data para o final do mês (último dia 23:59:59).
     * @return self Instância de Time no final do mês.
     */
    public function end_of_month(): self
    {
        $this->modify('last day of this month')->end_of_day();

        return $this;
    }

    /**
     * Verifica se a data atual está entre duas datas.
     * @param mixed $start Data inicial (pode ser string ou objeto DateTime).
     * @param mixed $end Data final (pode ser string ou objeto DateTime).
     * @return bool Retorna true se a data atual estiver entre as datas de início e fim (inclusive), false caso contrário.
     */
    public function is_between($start, $end): bool
    {
        $start = static::parse($start);
        $end   = static::parse($end);

        return $this >= $start && $this <= $end;
    }

    /**
     * Verifica se a data atual é passada.
     * @return bool Retorna true se a data atual for passada, false caso contrário.
     */
    public function is_past(): bool
    {
        return $this < new DateTime();
    }

    /**
     * Verifica se a data atual é futura.
     * @return bool Retorna true se a data atual for futura, false caso contrário.
     */
    public function is_future(): bool
    {
        return $this > new DateTime();
    }

    /**
     * Verifica se a data atual é hoje.
     * @return bool Retorna true se a data atual for hoje, false caso contrário.
     */
    public function is_today(): bool
    {
        return $this->format('Y-m-d') === (new DateTime())->format('Y-m-d');
    }

    /**
     * Retorna a data atual em formato SQL (Y-m-d\TH:i:s).
     * @return string Data atual em formato SQL.
     */
    public function to_sql(): string
    {
        return $this->format('Y-m-d\TH:i:s');
    }

    /**
     * Retorna a data atual em formato Brasileiro (d/m/Y H:i:s).
     * @return string Data atual em formato Brasileiro.
     */
    public function to_br(): string
    {
        return $this->format('d/m/Y H:i:s');
    }

    /**
     * Retorna a data atual em formato Brasileiro (d/m/Y).
     * @return string Data atual em formato Brasileiro.
     */
    public function to_date_br(): string
    {
        return $this->format('d/m/Y');
    }

    /**
     * Retorna a hora atual em formato (H:i:s).
     * @return string Hora atual em formato (H:i:s).
     */
    public function to_time(): string
    {
        return $this->format('H:i:s');
    }

    /**
     * Calcula a diferença entre a data atual e a data atual em formato amigável.
     * @return string Diferença entre a data atual e a data atual em formato amigável.
     */
    public function diff_for_humans(): string
    {
        $now    = new DateTime();
        $diff   = $now->diff($this);
        $isPast = $this < $now;
        $prefix = $isPast ? 'há ' : 'em ';

        if ($diff->y > 0) {
            return $prefix . $diff->y . ' ano' . ($diff->y > 1 ? 's' : '');
        }

        if ($diff->m > 0) {
            return $prefix . $diff->m . ' mê' . ($diff->m > 1 ? 'ses' : 's');
        }

        if ($diff->d > 0) {
            if ($diff->d === 1) {
                return $isPast ? 'ontem' : 'amanhã';
            }

            return $prefix . $diff->d . ' dia' . ($diff->d > 1 ? 's' : '');
        }

        if ($diff->h > 0) {
            return $prefix . $diff->h . ' hora' . ($diff->h > 1 ? 's' : '');
        }

        if ($diff->i > 0) {
            return $prefix . $diff->i . ' minuto' . ($diff->i > 1 ? 's' : '');
        }

        return 'agora mesmo';
    }

    /**
     * Retorna a data atual em formato SQL.
     * @return string Data atual em formato SQL.
     */
    public function __toString(): string
    {
        return $this->to_sql();
    }

    /**
     * Retorna a data atual em formato SQL.
     * @return string Data atual em formato SQL.
     */
    public function jsonSerialize(): mixed
    {
        return $this->to_sql();
    }
}
