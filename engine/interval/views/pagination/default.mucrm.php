<?php if ($paginator->lastPage > 1): ?>
    <div style="display: flex; align-items: center; justify-content: end; gap: 0.5rem; margin-top: 1.5rem;">

        <?php if ($paginator->currentPage > 1): ?>
            <a href="<?= $paginator->get_url($paginator->currentPage - 1) ?>"
                style="padding: 6px 12px; border: 1px solid #e5e5e5; border-radius: 4px; color: #000; background-color: #fff; font-weight: 600; text-decoration: none; display: inline-block;">
                &laquo;
            </a>
        <?php else: ?>
            <span
                style="padding: 6px 12px; border: 1px solid #e5e5e5; border-radius: 4px; color: #9ca3af; background-color: #f9fafb; cursor: not-allowed; font-weight: 600; display: inline-block;">
                &laquo;
            </span>
        <?php endif; ?>

        <?php foreach ($paginator->get_page_numbers() as $page): ?>
            <?php if ($page === '...'): ?>
                <span style="padding: 6px 12px; color: #6b7280; font-weight: 600; display: inline-block;">...</span>
            <?php elseif ($page == $paginator->currentPage): ?>
                <span
                    style="padding: 6px 12px; border: 1px solid #000; border-radius: 4px; color: #fff; background-color: #000; font-weight: 600; display: inline-block;">
                    <?= $page ?>
                </span>
            <?php else: ?>
                <a href="<?= $paginator->get_url($page) ?>"
                    style="padding: 6px 12px; border: 1px solid #e5e5e5; border-radius: 4px; color: #000; background-color: #fff; font-weight: 600; text-decoration: none; display: inline-block;">
                    <?= $page ?>
                </a>
            <?php endif; ?>
        <?php endforeach; ?>

        <?php if ($paginator->currentPage < $paginator->lastPage): ?>
            <a href="<?= $paginator->get_url($paginator->currentPage + 1) ?>"
                style="padding: 6px 12px; border: 1px solid #e5e5e5; border-radius: 4px; color: #000; background-color: #fff; font-weight: 600; text-decoration: none; display: inline-block;">
                &raquo;
            </a>
        <?php else: ?>
            <span
                style="padding: 6px 12px; border: 1px solid #e5e5e5; border-radius: 4px; color: #9ca3af; background-color: #f9fafb; cursor: not-allowed; font-weight: 600; display: inline-block;">
                &raquo;
            </span>
        <?php endif; ?>

    </div>
<?php endif; ?>