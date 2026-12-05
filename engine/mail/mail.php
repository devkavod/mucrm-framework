<?php

namespace MUCRM\engine\mail;

use MUCRM\engine\template\view;

/**
 * Base dos e-mails: cada e-mail define a view, o assunto e os dados.
 *
 *   class welcome_mail extends mail
 *   {
 *       public function __construct(private string $name) {}
 *
 *       public function view(): string    { return 'emails.welcome'; }
 *       public function subject(): string { return 'Bem-vindo!'; }
 *       public function data(): array     { return ['name' => $this->name]; }
 *   }
 *
 *   mailer::send('jogador@exemplo.com', new welcome_mail('Ana'));
 */
abstract class mail
{
    /**
     * View do corpo do e-mail.
     */
    abstract public function view(): string;

    /**
     * Assunto do e-mail.
     */
    abstract public function subject(): string;

    /**
     * Dados passados para a view.
     *
     * @return array<string, mixed>
     */
    abstract public function data(): array;

    /**
     * HTML final do e-mail.
     */
    public function render(): string
    {
        return view::render(
            $this->view(),
            $this->data()
        );
    }
}
