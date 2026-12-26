<?php

namespace MUCRM\engine\foundation;

use MUCRM\engine\template\view;

/**
 * Base for handlers that render views.
 *
 *   class news_handler extends f_controller
 *   {
 *       protected string $layout = '_layouts.app';
 *
 *       public function index()
 *       {
 *           return $this->title('News')->view('news.index', ['news' => news::query()->get()]);
 *       }
 *   }
 *
 * The view is printed once: when send_response() is called or, without that call, when PHP
 * destroys the handler.
 */
abstract class f_controller
{
    protected ?string $viewPath = null;

    /** @var array<string, mixed> */
    protected array $viewData = [];

    protected string $viewLayout = '_layouts.app';

    protected string $layout = '_layouts.app';

    /** Chooses the view and its data. It is printed later, by send_response(). */
    protected function view(string $view, array $data = []): static
    {
        $this->viewPath   = $view;
        $this->viewData   = $data;
        $this->viewLayout = $this->resolve_handler_layout();

        return $this;
    }

    /** Layout to use: the handler's $layout property, or the default one when it is empty. */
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
     * Theme written in $layout: 'dashboard._layouts.app' is the dashboard theme. Null when $layout has
     * only the layout ('dashboard' or '_layouts.app').
     */
    public function layout_theme(): ?string
    {
        return preg_match('/^([A-Za-z0-9_-]+)\._?layouts\./', $this->resolve_handler_layout(), $found) === 1 ? $found[1] : null;
    }

    /**
     * Sets the page title, description, and image (stored in the session for the layout).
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
     * Renders the view set by view(), if any, exactly once.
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
     * Renders the view if send_response() was never called.
     */
    public function __destruct()
    {
        $this->send_response();
    }
}
