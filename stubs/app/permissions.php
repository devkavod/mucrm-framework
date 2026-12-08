<?php

/**
 * Permissões: quem pode o quê.
 *
 * Cada permissão é uma closure que recebe o usuário logado (e, se precisar, o item) e
 * devolve true ou false. Use assim:
 *
 *   can('product.edit', $product)              no handler e na view (cannot() é o contrário)
 *   ->middleware('can:admin.access')           na rota: 403 para quem não pode
 *   props.can['admin.access']                  no Vue/React (só as que recebem apenas o usuário)
 *
 * Sem usuário logado a resposta é false, sem chamar a closure. Para liberar visitantes,
 * deixe o usuário anulável: fn (?user $user) => ...
 *
 * Cada módulo pode ter o próprio app/modules/{módulo}/permissions.php, e os nomes de lá
 * ganham o prefixo do módulo ('post.edit' no módulo blog é 'blog.post.edit'). Para trocar
 * a regra de um módulo, escreva aqui o nome completo: este arquivo vence.
 * Todas as permissões: php mucrm permission:list
 *
 * Documentação: https://mucrm.com.br/docs/core/permissions
 */

// use MUCRM\shared\models\{product, user};

return [
    // Roda antes de todas: true libera tudo, false nega tudo, null segue para a permissão.
    // '*' => fn (user $user) => $user->role === 'admin' ? true : null,

    // Só o usuário:
    // 'admin.access' => fn (user $user) => $user->role === 'admin',

    // Usuário e o item:
    // 'product.edit' => fn (user $user, product $product) => $product->user_id === $user->id,

    // Visitantes também:
    // 'catalog.view' => fn (?user $user) => true,
];
