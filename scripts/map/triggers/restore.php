<?php
/* params: "[max rank]". The player gets back every hit point and magic
 * point they lost: their wounds and spent magic, kept as negative pool
 * bonuses, are cleared. Effects stay. With a rank, only players of that
 * rank or lower: the others pass untouched. The cell's next trigger (a
 * `rez`) acts after. */
$restoreMaxRank = trim((string) $params);
if ($restoreMaxRank !== '' && (int) $player->data->rank > (int) $restoreMaxRank) {
    return;
}

(new \Classes\Db())->exe("DELETE FROM players_bonus WHERE player_id = ? AND name IN ('pv', 'pm') AND n < 0", [(int) $player->id]);
$player->refresh_caracs();
