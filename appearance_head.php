<?php /* Include inside <head> on every authenticated page. */ ?>
<link rel="stylesheet" href="docubiz_appearance.css?v=1">
<script src="docubiz_appearance.js?v=1" data-user="<?= (int)($_SESSION['user_id'] ?? 0) ?>"></script>
