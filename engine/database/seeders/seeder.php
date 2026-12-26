<?php

namespace MUCRM\engine\database\seeders;

/**
 * Seeder: writes rows to the database (initial data, test data).
 *
 * Project seeders live in database/seeders, under MUCRM\database\seeders; a
 * module's seeders live in app/modules/{module}/seeders. php mucrm db:seed runs
 * database_seeder, which calls the others in order:
 *
 *   class database_seeder extends seeder
 *   {
 *       public function run(): void
 *       {
 *           $this->call([
 *               brand_seeder::class,
 *               category_seeder::class,
 *           ]);
 *       }
 *   }
 *
 * To run just one: php mucrm db:seed --class=brand_seeder
 */
abstract class seeder
{
    /** Namespace of the project's seeders (database/seeders). */
    public const NAMESPACE = 'MUCRM\\database\\seeders\\';

    /** Receives the progress lines ("Seeding: ..."). During db:seed they go to the terminal. */
    private ?\Closure $note = null;

    /** Writes the data. */
    abstract public function run(): void;

    /**
     * Runs other seeders, in the given order.
     *
     * @param class-string<seeder>|list<class-string<seeder>> $classes
     */
    public function call(string|array $classes): void
    {
        foreach ((array) $classes as $class) {
            self::make($class, $this->note)->execute();
        }
    }

    /**
     * Builds a seeder from the short name (brand_seeder, in database/seeders) or the
     * full class (MUCRM\modules\blog\seeders\post_seeder).
     *
     * @param \Closure(string): void|null $note Receives the progress lines.
     * @throws \InvalidArgumentException If the class does not exist or is not a seeder.
     */
    public static function make(string $class, ?\Closure $note = null): self
    {
        self::register_autoload();

        $class = ltrim($class, '\\');

        if (!str_contains($class, '\\')) {
            $class = self::NAMESPACE . $class;
        }

        if (!class_exists($class)) {
            throw new \InvalidArgumentException("Seeder [{$class}] não encontrado.");
        }

        if (!is_subclass_of($class, self::class)) {
            throw new \InvalidArgumentException("[{$class}] precisa estender " . self::class . '.');
        }

        $seeder       = new $class();
        $seeder->note = $note;

        return $seeder;
    }

    /** Runs the seeder and reports the start and the end (with the time spent). */
    public function execute(): void
    {
        $name  = static::class;
        $short = str_starts_with($name, self::NAMESPACE) ? substr($name, strlen(self::NAMESPACE)) : $name;
        $start = microtime(true);

        $this->note("Seeding: {$short}");
        $this->run();
        $this->note(sprintf('Seeded:  %s (%d ms)', $short, (int) round((microtime(true) - $start) * 1000)));
    }

    private function note(string $message): void
    {
        if ($this->note !== null) {
            ($this->note)($message);
        }
    }

    /**
     * Teaches PHP to load MUCRM\database\seeders\brand_seeder from
     * database/seeders/brand_seeder.php, because Composer only looks for MUCRM\ inside app/.
     * The seeders of the modules (app/modules/...) are already loaded by Composer.
     */
    private static function register_autoload(): void
    {
        static $registered = false;

        if ($registered) {
            return;
        }

        $registered = true;

        spl_autoload_register(static function (string $class): void {
            if (!str_starts_with($class, self::NAMESPACE)) {
                return;
            }

            $relative = str_replace('\\', '/', substr($class, strlen(self::NAMESPACE)));
            $file     = base_path("database/seeders/{$relative}.php");

            if (is_file($file)) {
                require_once $file;
            }
        });
    }
}
