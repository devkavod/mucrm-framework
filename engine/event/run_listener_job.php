<?php

namespace MUCRM\engine\event;

use InvalidArgumentException;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\queue\job;
use RuntimeException;

/**
 * Runs on the worker a listener that has $queue = true (see event).
 *
 * Job data: ['listener' => class, 'data' => what came after the alias in event::dispatch()].
 * Inside data, a model becomes ['model' => class, 'id' => key] and an array becomes
 * ['array' => [...]], so an array sent by the app is never mistaken for a model.
 */
final class run_listener_job extends job
{
    /**
     * Builds the job for one listener.
     *
     * @param class-string             $listener
     * @param array<int|string, mixed> $data
     */
    public static function for(string $listener, array $data, string $queue): self
    {
        $job        = new self(['listener' => $listener, 'data' => self::pack($data, $listener)]);
        $job->queue = $queue !== '' ? $queue : 'default';

        return $job;
    }

    /** Checks that the class is a listener of the app and runs it. */
    public function handle(): void
    {
        $listener = (string) ($this->data['listener'] ?? '');

        if (!event::is_listener($listener)) {
            throw new RuntimeException("Listener [{$listener}] não encontrado em app/shared/listeners nem em app/modules/*/listeners.");
        }

        event::run_listener($listener, (array) self::unpack($this->data['data'] ?? null));
    }

    /** Turns the value into something JSON can store; unpack() turns it back. */
    private static function pack(mixed $value, string $listener): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if (is_array($value)) {
            return ['array' => array_map(static fn (mixed $item): mixed => self::pack($item, $listener), $value)];
        }

        if ($value instanceof model) {
            $id = $value->{$value->get_key_name()};

            if ($id === null) {
                throw new InvalidArgumentException('O listener ' . $listener . ' roda na fila e recebeu um ' . get_class($value) . ' que ainda não foi salvo.');
            }

            return ['model' => get_class($value), 'id' => $id];
        }

        throw new InvalidArgumentException(
            'O listener ' . $listener . ' roda na fila e não recebe ' . get_debug_type($value) . ': passe texto, número, array ou um model.'
        );
    }

    private static function unpack(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (isset($value['array'])) {
            return array_map(self::unpack(...), $value['array']);
        }

        $class = (string) ($value['model'] ?? '');

        if (!is_subclass_of($class, model::class)) {
            throw new RuntimeException("Model [{$class}] do listener não existe.");
        }

        return $class::find($value['id'])
            ?? throw new RuntimeException("{$class} {$value['id']} não está mais no banco.");
    }
}
