<?php

namespace MUCRM\engine\router;

/**
 * Trait router_regex_trait
 *
 * Fornece funcionalidades de processamento de expressões regulares para o roteamento.
 * Permite a conversão de parâmetros amigáveis (ex: {id:number}) em padrões Regex válidos.
 *
 * @package App\mucrm\engine\router
 */
trait router_regex_trait
{
    protected array $currentBindings = [];

    /**
     * Mapeamento de apelidos para padrões de Expressão Regular.
     *
     * - 'string': Alfanuméricos, hífens, underscores e colchetes.
     * - 'number': Apenas caracteres numéricos (0-9).
     * - 'any': Qualquer caractere exceto a barra (/).
     *
     * @var array<string, string>
     */
    protected array $patterns = [
        'string' => '(?P<%s>[a-zA-Z0-9\-_\[\]\(\)]+)',
        'number' => '(?P<%s>[0-9]+)',
        'any'    => '(?P<%s>[^/]+)',
    ];

    /**
     * Converte os placeholders de uma rota em padrões Regex capturáveis.
     *
     * Exemplo: '/perfil/{nome:string}' vira '/perfil/([a-zA-Z0-9\-_]+)'
     *
     * @param string $route A string original da rota definida no arquivo de rotas.
     *
     * @return string A rota processada pronta para ser usada com preg_match.
     */
    protected function parse_route(string $route): string
    {
        $this->currentBindings = [];

        return preg_replace_callback('~{([\w]+)(?::([\w]+))?}~', function ($matches) {
            $name         = $matches[1];
            $typeOrColumn = $matches[2] ?? 'any';

            if (isset($this->patterns[$typeOrColumn])) {
                $pattern = $this->patterns[$typeOrColumn];
            } else {
                if ($typeOrColumn !== 'any') {
                    $this->currentBindings[$name] = $typeOrColumn;
                }
                $pattern = $this->patterns['any'];
            }

            return sprintf($pattern, $name);
        }, $route);
    }
}
