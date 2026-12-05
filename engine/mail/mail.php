<?php

namespace MUCRM\engine\mail;

use MUCRM\engine\template\view;

abstract class mail
{
    /**
     * Nome da view
     */
    abstract public function view(): string;

    /**
     * Assunto
     */
    abstract public function subject(): string;

    /**
     * Dados
     */
    abstract public function data(): array;

    /**
     * Renderiza HTML final
     */
    public function render(): string
    {
        return view::render(
            $this->view(),
            $this->data()
        );
    }
}
