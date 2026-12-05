<?php

namespace MUCRM\engine\foundation;

use MUCRM\engine\template\view;

/**
 * Base de handlers que renderizam views.
 *
 *   class news_handler extends f_controller
 *   {
 *       protected string $layout = '_layouts.app';
 *
 *       public function index()
 *       {
 *           return $this->title('Notícias')->view('news.index', ['news' => news::query()->get()]);
 *       }
 *   }
 *
 * A view é renderizada uma única vez, por send_response() ou automaticamente
 * quando o handler é destruído.
 */
abstract class f_controller
{
    protected ?string $viewPath = null;

    /** @var array<string, mixed> */
    protected array $viewData = [];

    protected string $viewLayout = '_layouts.app';

    protected string $layout = '_layouts.app';

    protected function view(string $view, array $data = []): static
    {
        $this->viewPath   = $view;
        $this->viewData   = $data;
        $this->viewLayout = $this->resolve_handler_layout();

        return $this;
    }

    protected function resolve_handler_layout(): string
    {
        $reflection = new \ReflectionObject($this);

        if (!$reflection->hasProperty('layout')) {
            return $this->viewLayout;
        }

        $property = $reflection->getProperty('layout');

        if (!$property->isInitialized($this)) {
            return $this->viewLayout;
        }

        $layout = trim((string) $property->getValue($this));

        return $layout !== '' ? $layout : $this->viewLayout;
    }

    /**
     * Define título, descrição e imagem da página (guardados na sessão para o layout).
     */
    public function title(?string $title = null, ?string $description = null, ?string $image = null): static
    {
        unset($_SESSION['__page_title'], $_SESSION['__page_description'], $_SESSION['__page_image']);

        $_SESSION['__page_title']       = $title;
        $_SESSION['__page_description'] = $description;
        $_SESSION['__page_image']       = $image;

        return $this;
    }

    private bool $responseSent = false;

    /**
     * Renderiza a view definida por view(), se houver, uma única vez.
     */
    public function send_response(): void
    {
        if ($this->responseSent) {
            return;
        }

        if ($this->viewPath === null || $this->viewPath === '') {
            return;
        }

        $this->responseSent = true;
        echo view::render($this->viewPath, $this->viewData, $this->viewLayout);
    }

    /**
     * Garante a renderização caso send_response() não tenha sido chamado.
     */
    public function __destruct()
    {
        $this->send_response();
    }
}
