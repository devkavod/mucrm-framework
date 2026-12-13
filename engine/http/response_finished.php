<?php

namespace MUCRM\engine\http;

/**
 * A resposta terminou (redirect, json(), abort()...) numa requisição rodada dentro do
 * PHPUnit (testing\test_case). Numa requisição de verdade, o kernel encerra o script
 * com exit; no teste, o processo é o do PHPUnit, então o kernel lança este erro e o
 * test_case o pega para montar a resposta.
 *
 * É um \Error, e não uma \Exception: um catch (\Exception $e) do app não o engole.
 */
final class response_finished extends \Error
{
}
