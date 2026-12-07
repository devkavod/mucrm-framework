<?php

namespace MUCRM\engine\http;

/**
 * Objeto que um handler pode devolver para o router enviar
 * (ex.: inertia('Home') devolve uma inertia\response).
 */
interface responsable
{
    /** Envia status, cabeçalhos e corpo da resposta. */
    public function send(): void;
}
