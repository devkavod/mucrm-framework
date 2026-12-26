<?php

/**
 * Permissions: who can do what.
 *
 * Each permission is a closure that receives the signed-in user (and the item, when you need it)
 * and returns true or false. Use it like this:
 *
 *   can('product.edit', $product)              in the handler and the view (cannot() is the opposite)
 *   ->middleware('can:admin.access')           on the route: 403 for anyone who cannot
 *   props.can['admin.access']                  in Vue/React (only those that receive just the user)
 *
 * With nobody signed in, the answer is false and the closure is not called. To allow guests,
 * make the user nullable: fn (?user $user) => ...
 *
 * Each module can have its own app/modules/{module}/permissions.php, and names there
 * get the module prefix ('post.edit' in the blog module becomes 'blog.post.edit'). To replace
 * a module rule, write the full name here: this file wins.
 * Every permission: php mucrm permission:list
 *
 * Docs: https://mucrm.com.br/docs/core/permissions
 */

// use MUCRM\shared\models\{product, user};

return [
    // Runs before the rest: true allows everything, false denies everything, null goes on to the permission asked for.
    // '*' => fn (user $user) => $user->role === 'admin' ? true : null,

    // User only:
    // 'admin.access' => fn (user $user) => $user->role === 'admin',

    // User and the item:
    // 'product.edit' => fn (user $user, product $product) => $product->user_id === $user->id,

    // Guests too:
    // 'catalog.view' => fn (?user $user) => true,
];
