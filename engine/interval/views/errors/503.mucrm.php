<?php

// Modo manutenção (php mucrm down). Recebe $retry: segundos sugeridos para tentar de novo.
layout('errors.minimal', [
    'title'   => 'Em manutenção',
    'code'    => 503,
    'message' => 'Estamos fazendo uma manutenção rápida. Volte em alguns minutos.',
]);
