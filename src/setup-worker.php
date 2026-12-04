<?php

// Runs one job of the setup assistant, detached from the web request that started it:
//   php src/setup-worker.php <job id>      (the sudo password, if any, in LABELER_SUDO_PASSWORD)

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$root = dirname(__DIR__);
$setup = new Labeler\Setup(Labeler\Config::load($root), $root, new Labeler\Ssh((string) Labeler\Config::load($root)->get('data_dir'), $root, (string) getenv('LABELER_SSH_BIN')));
exit($setup->run((string) ($argv[1] ?? ''), (string) getenv('LABELER_SUDO_PASSWORD')) ? 0 : 1);
