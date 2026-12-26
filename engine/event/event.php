<?php

namespace MUCRM\engine\event;

use InvalidArgumentException;
use MUCRM\engine\core\kernel;
use MUCRM\engine\database\connection;
use MUCRM\engine\queue\queue;
use MUCRM\engine\testing\event_fake;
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
 *
 * Listeners
 *
 * When several parts of the system react to the same alias, each one is a listener, in
 * app/shared/listeners or app/modules/{module}/listeners. The event class does not change, and
 * is not even needed when there are listeners:
 *
 *   class update_customer_balance
 *   {
 *       protected string|array $listens = 'invoice_paid';   // or ['invoice_paid', 'invoice_refunded']
 *
 *       protected int    $priority     = 10;         // higher runs first (default 0)
 *       protected bool   $queue        = true;       // runs on the worker (default false: right away)
 *       protected string $on_queue     = 'finance';  // which queue (default 'default')
 *       protected bool   $after_commit = true;       // waits for the transaction to commit (default false)
 *
 *       public function handle(customer $customer, invoice $invoice): void { ... }
 *   }
 *
 * The event class runs first, then the listeners. They all get the same data. An exception in
 * a listener that runs right away reaches whoever dispatched, and the ones after it do not run.
 *
 * With $queue, a model goes on the queue as its class and id, and is read again from the
 * database on the worker; text, numbers, booleans and arrays go as they are. Any other object
 * is an error in dispatch(). Inside a transaction, the job only gets on the queue on commit.
 *
 * Create one with: php mucrm make:listener update_customer_balance --event=invoice_paid
 */
final class event
{
    /** @var array<string, list<class-string>>|null Alias => classes (null = the folders have not been read yet). */
    private static ?array $events = null;

    /** @var array<string, list<array{class: class-string, priority: int, queue: bool, on_queue: string, after_commit: bool}>>|null Alias => listeners, in the order they run. */
    private static ?array $listeners = null;

    /**
     * Runs the event.
     *
     * @param string $event   The $alias of the event class, or a name that listeners listen to.
     * @param mixed  ...$data Data for handle(), in order or by name (customer: $customer).
     */
    public static function dispatch(string $event, mixed ...$data): void
    {
        if (event_fake::active()) {
            event_fake::record($event, $data);

            return;
        }

        self::$events    ??= self::discover();
        self::$listeners ??= self::discover_listeners();

        $classes   = self::$events[$event] ?? [];
        $listeners = self::$listeners[$event] ?? [];

        if ($classes === [] && $listeners === []) {
            throw new InvalidArgumentException(
                "Evento [{$event}] não encontrado: nenhuma classe em app/shared/events ou app/modules/*/events tem \$alias = '{$event}'."
            );
        }

        // Two classes with the same alias: there is no way to know which one was meant.
        if (count($classes) > 1) {
            throw new InvalidArgumentException("Evento [{$event}] com alias repetido: " . implode(' e ', $classes) . '.');
        }

        if ($classes !== []) {
            $handler = new $classes[0]();

            if (!is_callable([$handler, 'handle'])) {
                throw new InvalidArgumentException("O evento {$classes[0]} precisa do método público handle().");
            }

            $handler->handle(...$data);
        }

        foreach ($listeners as $listener) {
            self::notify($listener, $data);
        }
    }

    /**
     * Runs one listener: on the queue, after the commit or right away.
     *
     * @param array{class: class-string, priority: int, queue: bool, on_queue: string, after_commit: bool} $listener
     * @param array<int|string, mixed> $data
     */
    private static function notify(array $listener, array $data): void
    {
        if ($listener['queue']) {
            // Inside a transaction, the queue already waits for the commit.
            queue::push(run_listener_job::for($listener['class'], $data, $listener['on_queue']));

            return;
        }

        $run = static fn () => self::run_listener($listener['class'], $data);

        $listener['after_commit'] ? connection::after_commit($run) : $run();
    }

    /**
     * Creates the listener and calls handle(). The worker also comes in here.
     *
     * @internal
     * @param array<int|string, mixed> $data
     */
    public static function run_listener(string $class, array $data): void
    {
        $listener = new $class();

        if (!is_callable([$listener, 'handle'])) {
            throw new InvalidArgumentException("O listener {$class} precisa do método público handle().");
        }

        $listener->handle(...$data);
    }

    /**
     * Is this class one of the app's listeners? The worker only runs those.
     *
     * @internal
     */
    public static function is_listener(string $class): bool
    {
        self::$listeners ??= self::discover_listeners();

        foreach (self::$listeners as $listeners) {
            if (in_array($class, array_column($listeners, 'class'), true)) {
                return true;
            }
        }

        return false;
    }

    /** Tests: forgets what was discovered. */
    public static function flush(): void
    {
        self::$events    = null;
        self::$listeners = null;
    }

    /**
     * Reads $alias from each class in the event folders, without creating the object.
     *
     * @return array<string, list<class-string>>
     */
    private static function discover(): array
    {
        $events = [];

        foreach (self::classes_in('events') as $class) {
            $alias = trim((string) ((new ReflectionClass($class))->getDefaultProperties()['alias'] ?? ''));

            if ($alias !== '') {
                $events[$alias][] = $class;
            }
        }

        return $events;
    }

    /**
     * Reads $listens and the settings of each class in the listener folders.
     *
     * @return array<string, list<array{class: class-string, priority: int, queue: bool, on_queue: string, after_commit: bool}>>
     */
    private static function discover_listeners(): array
    {
        $found = [];

        foreach (self::classes_in('listeners') as $class) {
            $properties = (new ReflectionClass($class))->getDefaultProperties();

            $listener = [
                'class'        => $class,
                'priority'     => (int) ($properties['priority'] ?? 0),
                'queue'        => (bool) ($properties['queue'] ?? false),
                'on_queue'     => (string) ($properties['on_queue'] ?? 'default'),
                'after_commit' => (bool) ($properties['after_commit'] ?? false),
            ];

            foreach (array_unique((array) ($properties['listens'] ?? [])) as $event) {
                $found[(string) $event][] = $listener;
            }
        }

        foreach ($found as &$listeners) {
            // Same priority: by class name, so the order is the same on every server.
            usort($listeners, static fn (array $a, array $b): int => [$b['priority'], $a['class']] <=> [$a['priority'], $b['class']]);
        }

        return $found;
    }

    /**
     * Concrete classes in app/shared/{$folder} and app/modules/{module}/{$folder}.
     *
     * @return list<class-string>
     */
    private static function classes_in(string $folder): array
    {
        $files = array_merge(
            glob(kernel::base_path("app/shared/{$folder}/*.php")) ?: [],
            glob(kernel::base_path("app/modules/*/{$folder}/*.php")) ?: []
        );

        $classes = [];

        foreach ($files as $file) {
            $class = mucrm_class_from_file($file);

            if ($class === null) {
                continue;
            }

            if (!class_exists($class)) {
                // Composer cannot find this class when the file name is different from the class name: load the file.
                require_once $file;
            }

            if (!class_exists($class, false)) {
                continue; // a trait or an interface
            }

            if (!(new ReflectionClass($class))->isAbstract()) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
