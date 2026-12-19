<?php
/* No params. The player gets back every hit point and magic point they
 * lost: their wounds and spent magic, kept as negative pool bonuses, are
 * cleared. Effects stay. The cell's next trigger (a `rez`) acts after. */
(new \Classes\Db())->exe("DELETE FROM players_bonus WHERE player_id = ? AND name IN ('pv', 'pm') AND n < 0", [(int) $player->id]);
$player->refresh_caracs();
