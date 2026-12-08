<?php

namespace MUCRM\engine\database\seeders;

/**
 * Seeder: grava dados no banco (dados iniciais, dados de teste), como no Laravel.
 *
 * Os do projeto ficam em database/seeders, no namespace MUCRM\database\seeders; os de um
 * módulo, em app/modules/{modulo}/seeders. O php mucrm db:seed roda o database_seeder, que
 * chama os outros na ordem certa:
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
 * Para rodar um só: php mucrm db:seed --class=brand_seeder
 */
abstract class seeder
{
    /** Namespace dos seeders do projeto (pasta database/seeders). */
    public const NAMESPACE = 'MUCRM\\database\\seeders\\';

    /** Recebe as linhas de progresso ("Seeding: ...") — no db:seed, o terminal. */
    private ?\Closure $note = null;

    /** Grava os dados. */
    abstract public function run(): void;

    /**
     * Roda outros seeders, na ordem dada.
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
     * Cria o seeder pelo nome curto (brand_seeder, em database/seeders) ou pela classe completa
     * (MUCRM\modules\blog\seeders\post_seeder).
     *
     * @param \Closure(string): void|null $note Recebe as linhas de progresso.
     * @throws \InvalidArgumentException Se a classe não existir ou não for um seeder.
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

    /** Roda o seeder, avisando o início e o fim (com o tempo gasto). */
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
     * database/seeders não está no autoload do Composer (MUCRM\ → app/): o engine carrega
     * MUCRM\database\seeders\brand_seeder de database/seeders/brand_seeder.php.
     * Os seeders de módulo (app/modules/...) já vêm pelo Composer.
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
