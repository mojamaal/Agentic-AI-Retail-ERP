<div class="page-end-spacer"></div>
</main>
</div>
</div>
<?php if (can('ai.use')):
    if (($bodyClass ?? '') !== 'assistant-page') ai_dock(); ?>
<script>window.AI = <?= json_encode(ai_client_config(), JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<?php endif; ?>
<script src="<?= e(app_url('/assets/js/app.js')) ?>?v=12"></script>
<?php if (can('ai.use')): ?><script src="<?= e(app_url('/assets/js/copilot.js')) ?>?v=11"></script><?php endif; ?>
<?php foreach ($pageScripts ?? [] as $src): ?><script src="<?= e($src) ?>"></script><?php endforeach; ?>
<!-- calimax-erp build 6cf0994a11fe60b8 -->
</body>
</html>
