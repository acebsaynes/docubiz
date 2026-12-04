<?php
// Shared preference functions. No output or session changes on include.
function npDefaults(): array {
    return [
        'newsletters'=>[0,0,1], 'team_updates'=>[1,1,0], 'invitations'=>[0,0,1],
        'announcements'=>[1,1,1], 'messages'=>[0,0,1], 'message_reminders'=>[1,1,0],
        'group_messages'=>[0,0,1], 'mentions'=>[1,1,1],
        'calendar'=>[0,1,0], 'projects'=>[0,1,0], 'reminders'=>[0,1,0],
        'tasks'=>[0,1,0], 'inventory'=>[0,1,0], 'shared_files'=>[0,1,0], 'polls'=>[0,1,0]
    ];
}
function npLoad(mysqli $conn, int $uid): array {
    $defaults=['mode'=>'normal','channels'=>npDefaults()];
    $s=$conn->prepare('SELECT preference_json FROM user_notification_preferences WHERE user_id=?');
    if (!$s) throw new RuntimeException('Cannot read preferences');
    $s->bind_param('i',$uid); if (!$s->execute()) throw new RuntimeException('Cannot read preferences');
    $s->bind_result($raw); $found=$s->fetch(); $s->close();
    if (!$found) return $defaults;
    $saved=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($saved)) throw new RuntimeException('Invalid preferences');
    if (in_array($saved['mode']??null,['normal','off','email'],true)) $defaults['mode']=$saved['mode'];
    foreach ($defaults['channels'] as $key=>$row) {
        foreach ($row as $i=>$value) {
            if (isset($saved['channels'][$key][$i])) $defaults['channels'][$key][$i]=(int)($saved['channels'][$key][$i]===1);
        }
    }
    return $defaults;
}
function npSave(mysqli $conn,int $uid,array $prefs): void {
    $json=json_encode($prefs,JSON_THROW_ON_ERROR);
    $s=$conn->prepare('INSERT INTO user_notification_preferences (user_id,preference_json) VALUES (?,?) ON DUPLICATE KEY UPDATE preference_json=VALUES(preference_json)');
    if (!$s) throw new RuntimeException('Cannot save preferences');
    $s->bind_param('is',$uid,$json); if (!$s->execute()) throw new RuntimeException('Cannot save preferences'); $s->close();
}
function npAllows(array $prefs,string $category,int $channel): bool {
    if ($prefs['mode']==='off') return false;
    if ($prefs['mode']==='email') return $channel===2;
    return (bool)($prefs['channels'][$category][$channel]??($channel===1));
}
function npFilterInApp(array $items,array $prefs): array {
    $map=['file'=>'shared_files','poll'=>'polls','event'=>'calendar','project'=>'projects','reminder'=>'reminders','task'=>'tasks','inventory'=>'inventory','newsletter'=>'newsletters','team_update'=>'team_updates','invitation'=>'invitations','announcement'=>'announcements','message'=>'messages','message_reminder'=>'message_reminders','group_message'=>'group_messages','mention'=>'mentions'];
    return array_filter($items,static function($item)use($map,$prefs){return npAllows($prefs,$map[$item['kind']??'']??'unknown',1);});
}
