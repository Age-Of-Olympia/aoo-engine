<?php
use Classes\Command;
use Classes\Argument;
use Classes\Db;
use Classes\Item;
use Classes\Player;
use Classes\Log;
use Classes\File;
use App\Factory\PlayerFactory;
class PlayerCmd extends Command
{
    public function __construct() {
        parent::__construct("player",[new Argument('action',false), new Argument('mat',false), new Argument('option1',true), new Argument('option2',true)]);
        parent::setDescription(<<<EOT
Manipule la table "players et les éléments associés à un player
Exemple:
> player create Ocyrhoée elfe        (PNJ)
> player create Orcrist olympien,pj  (PJ)
> player edit Finn race lutin
> player edit 1 name Léo
> player additem Orcrist or 100
> player additem 1 1 -100
> player addbank Orcrist pierre 100
> player addlog Orcrist "this is a log to be added"
> player deletelastlog Orcrist
> player addupgrade Ocyrhoée Mvt
> player addupgrade Shaolan A 12
> player removeupgrade Orcrist A 
> player removeupgrade Leyrion Agi 2
> player checkpi Orcrist
> player checkpi Orcrist fixpi
EOT);
    }

    /** Sub-commands the character sheet or the PNJ page also offer share their level. */
    public function accessKey(array $argumentValues): ?string
    {
        $action = strtolower($argumentValues[0]);
        if ($action === 'create') {
            // "race,pj" creates a PJ, a bare race a PNJ: see create_player()
            return str_ends_with(strtolower($argumentValues[2] ?? ''), ',pj') ? 'console.player' : 'players.npcs';
        }
        if ($action === 'removeupgrade') {
            return $this->rightOnCharacter('players.rank-removal', $argumentValues[1] ?? null);
        }
        // The race sets a character's base caracs, so changing it is a progression edit.
        $changesCaracs = in_array($action, ['addxp', 'addupgrade', 'checkpi'], true)
            || ($action === 'edit' && strtolower($argumentValues[2] ?? '') === 'race');
        if ($changesCaracs) {
            return $this->rightOnCharacter('players.progression', $argumentValues[1] ?? null);
        }
        if (in_array($action, ['edit', 'additem', 'unequip'], true)) {
            return $this->rightOnCharacter('players.sheet', $argumentValues[1] ?? null);
        }
        return $this->rightOnCharacter('console.player', $argumentValues[1] ?? null);
    }

    public function execute(  array $argumentValues ) : string
    {

        $action = strtolower($argumentValues[0]);


        if($action == 'create'){
            return create_player($argumentValues);
        }

        $player=parent::getPlayer($argumentValues[1]);
        if(!$player)
        {
            $this->result->Warning('Player '. $argumentValues[1] .' not found');
            return "";
        }
        $player->get_data();

        if($action == 'unequip'){
            return unequip_player($argumentValues, $player);
        }

        if($action == 'msg'){
            return msg_player($argumentValues, $player);
        }

        if($action == 'purge'){
            return purge_player($argumentValues, $player);
        }


        if($action == 'additem' || $action == 'addbank'){
            return add_item($argumentValues, $player);

        }

        if($action == 'addxp'){
            return add_xp($argumentValues, $player);
        }

        if($action == 'checkpi'){
            return $this->check_pi($argumentValues, $player);
        }

        if($action == 'addupgrade'){
            return add_upgrade($argumentValues,$player);
        }

        if($action == 'removeupgrade'){
            return remove_upgrade($argumentValues,$player);
        }

        if($action == 'addlog'){
            return add_log($argumentValues,$player);
        }

        if($action == 'deletelastlog'){
            return delete_last_log($player);
        }

        if($action == 'edit'){
            return edit_player($argumentValues,$player);
        }

        return '<font color="orange">Action : '.$action.' unknown</font>';
    }

    function check_pi($argumentValues,Player $player)
    {
        $alsoFixPi = false;
        if(isset($argumentValues[2]) && $argumentValues[2] == 'fixpi'){

            $alsoFixPi = true;
        }

        $playerUpgradesCost = 0;
        $playerUpgrades=$player->get_detailed('upgrades');
        foreach($playerUpgrades as $e){
                $playerUpgradesCost+= $e->cost;
        }
        $playerPiFromXp = min($player->data->xp, SEASON_XP);
        $offsetPi=$playerPiFromXp - $player->data->pi - $playerUpgradesCost;

        if($offsetPi==0){
          $this->result->log( $player->data->name .' ok');
        }
        else
        {
            $this->result->Warning( $player->data->name .' diff '. $offsetPi .'pi');
        }
        


        if($alsoFixPi && $offsetPi!=0){
            (new \App\Service\ProgressionService())->addPi((int) $player->id, (int) $offsetPi);
            $this->result->log( $player->data->name .' adding '. $offsetPi .'pi');
            $player->refresh_data();
        }
    

        return "";
    }
}

function create_player($argumentValues){

    $name = $argumentValues[1];


    $optList = explode(',', $argumentValues[2]);


    // A PNJ unless the race carries ",pj": a PJ is the rare case.
    $race = $optList[0];
    $kind = strtolower($optList[1] ?? 'pnj');

    if(count($optList) > 2 || !in_array($kind, ['pnj', 'pj'], true)){

        return 'invalid option ('. $argumentValues[2] .'). Must be: "race" (PNJ) or "race,pj" (PJ), ie. "elfe" or "lutin,pj"';
    }

    $pnj = $kind === 'pnj';


    if(!$raceJson = (new \App\Service\RaceService())->getRaceData($race)){

        return '<font color="red">invalid race ('. $race .')</font>';
    }


    $lastId = Player::put_player($name, $race, $pnj);


    $pnjTxt = ($pnj) ? 'pnj=true' : 'pnj=false';


    return 'player '. $name .' created ('. $raceJson->name .', '. $pnjTxt .') <a href="#" OnClick="document.getElementById(\'input-line\').value = \'session open '. $lastId .'\'; document.getElementById(\'input-line\').focus()">mat: '. $lastId .'</a>';
}

function edit_player($argumentValues, $player){

    if(!isset($argumentValues[2])){

        return '<font color="red">invalid argument option1 ('. $argumentValues[2] .').<br />
                Usage: player edit [mat] [field] [value] ie player edit Orcrist name "Orcrist le Vénérable"</font>';
    }

    if(!isset($argumentValues[3])){

        return '<font color="red">invalid argument option2 ('. $argumentValues[3] .').<br />
                Usage: player edit [mat] [field] [value] ie player edit Orcrist name "Orcrist le Vénérable"</font>';
    }


    $field = $argumentValues[2];

    $value = $argumentValues[3];


    if(in_array($field, array('id','coords_id','mail','plain_mail','psw','ip'))){

        return '<font color="orange">field "'. $field .'" is protected</font>';
    }

    // Read into data from accounts, turns and progression, not from players
    if(in_array($field, array('email_bonus','lastLoginTime','nextTurnTime','lastActionTime','nextTurnRescheduled','antiBerserkTime','xp','rank','bonus_points','pi'))){

        return '<font color="orange">field "'. $field .'" is not a players column, use the admin character sheet</font>';
    }


    if(!isset($player->data->$field)){

        return '<font color="red">invalid field option ('. $field .') does not exists.</font>';
    }

    if(is_numeric($player->data->$field) && !is_numeric($value)){

        return '<font color="red">invalid value option ('. $value .') this field require numeric value.</font>';
    }


    $sql = '
            UPDATE players
            SET
            `'. $field .'` = ?
            WHERE
            id = ?
            ';

    $db = new Db();

    // Any column may be drawn (race, avatar) or move the entity (coords_id): before and after.
    \App\Service\Map\BoardChanges::entity((int) $player->id);
    $sql = $db->exe($sql, array($value, $player->id));
    \App\Service\Map\BoardChanges::entity((int) $player->id);


    $player->refresh_data();
    $player->refresh_caracs();


    return 'player '. $player->data->name .': field "'. $field .'" changed to value "'. $value .'"';
}

function msg_player($argumentValues, $player){


    $data = $argumentValues[2];

    $path = 'datas/private/players/'. $player->id .'.msg.html';

    File::write($path, $data);

    return $player->data->name .' new landing msg:<br />'. htmlentities($data);
}

function unequip_player($argumentValues, $player){


    if(!isset($argumentValues[2])){

        return '<font color="red">error: missing arg2 "emplacement", ie. "player unequip Orcrist main1"';
    }

    ob_start();

    $data = $argumentValues[2];

    if(!in_array($data, ITEM_EMPLACEMENT_FORMAT)){

        echo '<font color="orange">unvalid emplacement</font>';
    }

    else{

        $sql = 'UPDATE players_items SET equiped = "" WHERE player_id = ? AND equiped = ?';

        $db = new Db();

        $db->exe($sql, array($player->id, $data));

        $player->refresh_caracs();
        \App\Service\Map\BoardChanges::viewer((int) $player->id);

        echo $player->data->name .' unequiped '. $data;
    }

    return ob_get_clean();
}

function purge_player($argumentValues, $player){

    $cacheName = isset($argumentValues[2]) ? strtolower($argumentValues[2]) : 'view';
    $targetPlayer = isset($argumentValues[3]) ? strtolower($argumentValues[3]) : 'target';

    if(!in_array($cacheName, array('view','allcaches','playerdata'))){
        return '<font color="red">error: invalid arg1 "'. $cacheName .'", must be "view", "allcaches" or "playerdata"</font>';
    }

    if($targetPlayer!='target' && $targetPlayer != 'allplayers'){
        return '<font color="red">error: invalid arg2 "'. $targetPlayer .'", must be "target" or "allplayers"</font>';
    }

    /* Player data is no longer cached in files: only the board (.svg)
     * and the kills page (.kills.html) remain. .msg.html is NOT a cache
     * (landing message), never delete it. "playerdata" stays accepted
     * and purges leftover .json files from the old system. */
    if($targetPlayer=='target')
    {
        if($cacheName == 'view'){

            \App\Service\Map\BoardChanges::viewer((int) $player->id);
            $files = array();
        }
        elseif($cacheName == 'allcaches'){

            \App\Service\Map\BoardChanges::viewer((int) $player->id);
            $files = glob('datas/private/players/'. $player->id .'.kills.html');
        }
        elseif($cacheName == 'playerdata'){

            $files = glob('datas/private/players/'. $player->id .'*.json');
        }
    }
    elseif($targetPlayer == 'allplayers'){

        if($cacheName == 'view'){

            \App\Service\Map\BoardChanges::world();
            $files = array();
        }
        elseif($cacheName == 'allcaches'){

            \App\Service\Map\BoardChanges::world();
            $files = glob('datas/private/players/*.kills.html');
        }
        elseif($cacheName == 'playerdata'){

            $files = glob('datas/private/players/*.json');
        }
    }

    ob_start();

    foreach($files as $file){
        if (file_exists($file)) {
            unlink($file); // Delete the file
        }
        echo $file;
    }

    $return = ob_get_clean();

    return 'Purge cache "'. $cacheName .'" for "'. $targetPlayer .'" done:'.$return;
}

function add_item( $argumentValues,  $player)
{
    $action = strtolower($argumentValues[0]);
    if(!isset($argumentValues[2])){

        return '<font color="red">error missing option1 [item id or name]. usage: player additem [mat] [existing item id or name] [number]</font>';
    }

    if(!isset($argumentValues[3])){

        return '<font color="red">error missing option2 [number]. usage: player additem [mat] [existing item id or name] [number]</font>';
    }

    ob_start();

    if(is_numeric($argumentValues[2])){

        $item = new Item($argumentValues[2]);
    }
    else{

        $item = Item::get_item_by_name($argumentValues[2]);
    }

    $item->get_data();

    $bank = ($action == 'addbank') ? true : false;

    $place = ($action == 'addbank') ? 'bank' : 'inventory';

    $item->add_item($player, $argumentValues[3], $bank);

    $return = ob_get_clean();

    return 'player '. $player->data->name .': '. $item->data->name .' x'. $argumentValues[3] .' added to '. $place;

}

function add_xp($argumentValues, $player)
{

    if(!isset($argumentValues[2])){

        return '<font color="red">error missing option1 [xp]. usage: player addxp [mat] [xp]</font>';
    }

    $player->put_xp($argumentValues[2]);

    return $argumentValues[2] .'Xp et Pi ajoutés à '. $player->data->name;
}



function add_upgrade($argumentValues, $player)
{

    if(!isset($argumentValues[2])){
        return '<font color="red">error missing option1. usage: player addupgrade [mat or name] [carac] [n (optionnal default is 1)]</font>';
    }

    if($player->id >0){
        return '<font color="red">Do not use this command for PJ this is only to upgrade PNJs</font>';
    }

    $upgradeName = strtolower($argumentValues[2]);
    if(!array_key_exists($upgradeName, CARACS)){
        return '<font color="red">error unknown upgrade</font>';
    }
    if (isset($argumentValues[3])){
        $n = $argumentValues[3];
        if( filter_var($n, FILTER_VALIDATE_INT) !== false && $n != 0) {
            if($n >0){
                for ($i = 0; $i < abs($n); $i++) {
                    $player->put_upgrade($upgradeName, 0);
                }
            }else{
                $player->remove_upgrade($upgradeName, $n*-1);
                return $argumentValues[2] .' retiré à '. $player->data->name;

            }
        }else{
            return '<font color="red">Invalid number of ugrade to add</font>';
        }
    } else {
        $player->put_upgrade($upgradeName, 0);
    }

    return $argumentValues[2] .' ajouté à '. $player->data->name;
}

function remove_upgrade($argumentValues, $player)
{
    if(!isset($argumentValues[2])){
        return '<font color="red">error missing option1. usage: player removeupgrade [mat or name] [carac] [n (optionnal default is 1)]</font>';
    }

    if(!isset($argumentValues[2])){
        return '<font color="red">error missing option1. usage: player removeupgrade [mat or name] [carac] [n (optionnal default is 1)]</font>';
    }

    $upgradeName = strtolower($argumentValues[2]);
    if(!array_key_exists($upgradeName, CARACS)){
        return '<font color="red">error unknown upgrade</font>';
    }
    $n = 1 ;
    if (isset($argumentValues[3])){
        $n = $argumentValues[3];
        if( filter_var($n, FILTER_VALIDATE_INT) === false || $n == 0) {
            return '<font color="red">Invalid number of ugrade to remove</font>';
        }
    }
    $player->remove_upgrade($upgradeName, $n);

    return $n . ' '.$argumentValues[2] .' retiré à '. $player->data->name;
}

function add_log($argumentValues, $player){

    if(!isset($argumentValues[2])){

        return '<font color="red">error missing option1 [target id or name]. usage: player addlog [mat]  [target id or name] [text]</font>';
    }

    if(!isset($argumentValues[3])){

        return '<font color="red">error missing option2 [text]. usage: player addlog [mat]  [target id or name] [text]</font>';
    }

    if(is_numeric($argumentValues[2])){

        $target = new Player($argumentValues[2]);
    }
    else{

        $target = PlayerFactory::legacyByName($argumentValues[2]);
        if($target === null){
            return '<font color="red">error target '. $argumentValues[2] .' not found</font>';
        }
    }


    $target->get_data();

    Log::put($player, $target, $argumentValues[3], type:"console");

    return $player->data->name .' to '. $target->data->name .' log added: "'. $argumentValues[3] .'"';
}

function delete_last_log($player){

    $sql = 'DELETE FROM players_logs WHERE player_id = ? ORDER BY time DESC LIMIT 1';

    $db = new Db();

    $db->exe($sql, $player->id);

    return $player->data->name .' last log deleted';
}