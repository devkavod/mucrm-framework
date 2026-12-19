<?php

namespace MUCRM\engine\event;

use InvalidArgumentException;
use MUCRM\engine\core\kernel;
use ReflectionClass;

/**
 * Write the code once, fire it by its alias from anywhere.
 *
 *   // app/shared/events/send_invoice_receipt.php (any class name)
 *   class send_invoice_receipt
 *   {
 *       protected string $alias = 'invoice_paid';
 *
 *       public function handle(customer $customer, invoice $invoice): void
 *       {
 *           mailer::queue($customer->email, new invoice_paid_mail($invoice));
 *           $customer->notify(new invoice_paid_notification($invoice));
 *       }
 *   }
 *
 *   // in any handler, job or command
 *   event::dispatch('invoice_paid', $customer, $invoice);
 *
 * What comes after the alias goes to handle(), in the same order. Events live in
 * app/shared/events and app/modules/{module}/events; a class without $alias is ignored.
 * Create one with: php mucrm make:event send_invoice_receipt --alias=invoice_paid
 *
 * handle() runs right away, and an exception inside it reaches whoever dispatched.
 * For heavy work, queue it inside handle() (mailer::queue() or a job).
 */
final class event
{
    /** @var array<string, list<class-string>>|null Alias => classes (null = the folders have not been read yet). */
    private static ?array $events = null;

    /**
     * Runs the event.
     *
     * @param string $event   The $alias of the event class.
     * @param mixed  ...$data Data for handle(), in order or by name (customer: $customer).
     */
    public static function dispatch(string $event, mixed ...$data): void
    {
        self::$events ??= self::discover();

        $classes = self::$events[$event] ?? [];

        if ($classes === []) {
            throw new InvalidArgumentException(
                "Evento [{$event}] não encontrado: nenhuma classe em app/shared/events ou app/modules/*/events tem \$alias = '{$event}'."
            );
        }

        // Two classes with one alias: running either of them could be the wrong one.
        if (count($classes) > 1) {
            throw new InvalidArgumentException("Evento [{$event}] com alias repetido: " . implode(' e ', $classes) . '.');
        }

        $handler = new $classes[0]();

        if (!is_callable([$handler, 'handle'])) {
            throw new InvalidArgumentException("O evento {$classes[0]} precisa do método público handle().");
        }

        $handler->handle(...$data);
    }

    /** Tests: forgets what was discovered. */
    public static function flush(): void
    {
        self::$events = null;
    }

    /**
     * Reads $alias from each class in the event folders, without creating the object.
     *
     * @return array<string, list<class-string>>
     */
    private static function discover(): array
    {
        $files = array_merge(
            glob(kernel::base_path('app/shared/events/*.php')) ?: [],
            glob(kernel::base_path('app/modules/*/events/*.php')) ?: []
        );

        $events = [];

        foreach ($files as $file) {
            $class = mucrm_class_from_file($file);

            if ($class === null) {
                continue;
            }

            if (!class_exists($class)) {
                // Outside the project autoload (the file name differs from the class): load the file.
                require_once $file;
            }

            if (!class_exists($class, false)) {
                continue; // a trait or an interface
            }

            $reflection = new ReflectionClass($class);
            $alias      = trim((string) ($reflection->getDefaultProperties()['alias'] ?? ''));

            if ($alias !== '' && !$reflection->isAbstract()) {
                $events[$alias][] = $class;
            }
        }

        return $events;
    }
}
