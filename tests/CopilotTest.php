<?php
declare(strict_types=1);

use ChatMind\Chat\Copilot;
use ChatMind\Chat\Sync;

test('Copilot: lists chats waiting on you and recent promises', function () {
    $u = sync_user('Max');
    $t = time() - 3600;
    Sync::ingest($u, 'Max', 'whatsapp', [
        ['external_id' => 'w1@s.whatsapp.net', 'title' => 'Asks', 'messages' => [wa_msg('w1', $t, 'olá', true), wa_msg('w2', $t + 9, 'podes mandar o PDF?')]],
        ['external_id' => 'w2@s.whatsapp.net', 'title' => 'Answered', 'messages' => [wa_msg('w3', $t, 'vens hoje?'), wa_msg('w4', $t + 9, 'vou mandar a morada amanhã', true)]],
        ['external_id' => 'w3@s.whatsapp.net', 'title' => 'Statement', 'messages' => [wa_msg('w5', $t, 'cheguei a casa')]],
        ['external_id' => 'w4@s.whatsapp.net', 'title' => 'Old', 'messages' => [wa_msg('w6', time() - 40 * 86400, 'podes ligar?')]],
    ]);
    T::eq(['Asks'], array_column(Copilot::waiting($u), 'title'), 'only recent, unanswered asks');
    $p = Copilot::promises($u);
    T::eq(['Answered'], array_column($p, 'title'));
    T::ok(str_contains($p[0]['body'], 'vou mandar'));
});
