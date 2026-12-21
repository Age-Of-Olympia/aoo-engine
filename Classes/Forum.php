<?php
namespace Classes;

use App\Factory\PlayerFactory;
use App\Service\FactionService;
use App\Service\ReputationService;
use App\Service\ReputationSettingsService;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class Forum{
    public static int $PostsPerPage = 5;

    public static function get_views($topJson){


        if(!isset($topJson->views)){

            return array();
        }

        return $topJson->views;
    }


    public static function put_view($topJson, $lastRenderedPost){

        if(!isset($topJson->views)){

            $topJson->views = (object)array();
        }
        $playerId = $_SESSION['playerId'];
        if(is_array($topJson->views) && array_is_list($topJson->views)){ //migrate
            $oldViews = $topJson->views;
            $topJson->views = (object)array();
            foreach($oldViews as $playerIdMigrate){
                $topJson->views->{$playerIdMigrate} = $topJson->last->time;
            }
        }else{
            if(isset($topJson->views->$playerId) && $topJson->views->$playerId >= $lastRenderedPost){
                return false;
            }
        }
       
           
        $topJson->views->{$playerId} = $lastRenderedPost;

        $data = Json::encode($topJson);

        Json::write_json('datas/private/forum/topics/'. $topJson->name .'.json', $data);

        /* Un sujet vient d'être lu : le badge forum du bandeau haut
         * (TopBarView::unreadForumCount) recompte au prochain rendu. */
        unset($_SESSION['forumUnreadCache']);

        if($topJson->forum_id == 'Missives')
        {
            // put viewed in db
            $sql = 'UPDATE players_forum_missives SET viewed = 1, last_post=? WHERE player_id = ? AND name = ? AND last_post <?';

            $db = new Db();

            $db->exe($sql, array($lastRenderedPost,$playerId, $topJson->name,$lastRenderedPost));
        }
        return true;
    }


    public static function give_reward($postJson, $reward){


        if(!isset($postJson->rewards)){

            $postJson->rewards = array();
        }


        (new ReputationService())->add((int) $postJson->author, (float) $reward->pr);


        $postJson->rewards[] = (object) $reward;


        $data = Json::encode($postJson);

        Json::write_json('datas/private/forum/posts/'. $postJson->name .'.json', $data);


        return true;
    }


    public static function approve($topJson){


        if(!empty($topJson->approved)){

            return false;
        }


        $topJson->approved = 1;


        $data = Json::encode($topJson);

        Json::write_json('datas/private/forum/topics/'. $topJson->name .'.json', $data);


        return true;
    }


    /**
     * Soft delete or restore ($hidden = null): the file stays.
     * Readers get a placeholder, or nothing at all when $hidden.
     */
    public static function set_post_deleted(object $postJson, ?bool $hidden): void{

        if($hidden === null){
            unset($postJson->deleted);
        }
        else{
            $postJson->deleted = (object) array('time'=>time(), 'hidden'=>$hidden);
        }

        Json::write_json('datas/private/forum/posts/'. $postJson->name .'.json', Json::encode($postJson));

        $topJson = json()->decode('forum', 'topics/'. $postJson->top_id);

        self::refresh_last($topJson);

        if($hidden !== null){
            (new Db())->delete('forums_keywords', array('postName'=>$postJson->name));
        }
        elseif($topJson->forum_id != 'Missives'){
            self::put_keywords($postJson->name, $postJson->text, deleteBefore: true);
        }
    }


    /**
     * Points the topic's last reply at its newest post still standing:
     * a hidden or deleted post is no reply. Left as is when none stands.
     */
    public static function refresh_last(object $topJson): void{

        foreach(array_reverse($topJson->posts) as $post){

            $postJson = json()->decode('forum', 'posts/'. $post->name);

            if(!empty($postJson->deleted)){
                continue;
            }

            if($topJson->last->time != $postJson->name){
                $topJson->last = (object) array('author'=>$postJson->author, 'time'=>$postJson->name);
                Json::write_json('datas/private/forum/topics/'. $topJson->name .'.json', Json::encode($topJson));
            }

            return;
        }
    }


    public static function get_pages($postTotal):int{
       return ceil($postTotal / Forum::$PostsPerPage);
    }


    public static function refresh_last_posts($topicName){



        $topJson = json()->decode('forum', 'topics/'. $topicName);

        if(strlen($topJson->title) > 10){
            $topName = mb_substr($topJson->title, 0, 10);
            $topName = htmlentities($topName,ENT_HTML5, "UTF-8") .'...';
        }

        else{

            $topName = htmlentities($topJson->title,ENT_HTML5, "UTF-8") .'';
        }


        $postJson = json()->decode('forum', 'posts/'. end($topJson->posts)->name);

        $author = PlayerFactory::legacy((int) $postJson->author);
        $author->get_data();

        $pageN = self::get_pages(count($topJson->posts));

        $topName = 'Dans <a href="forum.php?topic='. htmlentities($topJson->name) .'&page='. $pageN .'#'. $postJson->name .'">'. $topName .'</a> par '. $author->data->name;


        $lastPosts = json()->decode('forum', 'lastPosts');


        $forumJson = json()->decode('forum', 'forums/'. $topJson->forum_id);


        if(!empty($forumJson->factions)){


            foreach($forumJson->factions as $faction){


                if(!isset($lastPosts->$faction)){

                    $lastPosts->$faction = (object) array();
                }


                $lastPosts->$faction->text = $topName;
                $lastPosts->$faction->time = time();
            }
        }

        else{


            $lastPosts->general->text = $topName;
            $lastPosts->general->time = time();
        }

        $data = Json::encode($lastPosts);

        Json::write_json('datas/private/forum/lastPosts.json', $data);
    }


    public static function get_most_recent($dir) {

        $latestFile = null;
        $latestTime = 0;

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $fileTime = $file->getMTime();
                if ($fileTime > $latestTime) {
                    $latestTime = $fileTime;
                    $latestFile = $file->getFilename();
                }
            }
        }

        if ($latestFile !== null) {
            return pathinfo($latestFile, PATHINFO_FILENAME); // Retourne le nom sans l'extension
        }

        return null;
    }


    /**
     * A faction-bound forum is open to a member whose rank holds showForum,
     * in the public or the secret faction the forum belongs to.
     */
    public static function may_access($player, $forumJson): bool{

        if(empty($forumJson->factions)){

            return true;
        }

        if(!isset($player->data)){

            $player->get_data();
        }

        $factionService = new \App\Service\FactionService();

        foreach([$player->data->faction, $player->data->secretFaction] as $code){

            if($code != '' && in_array($code, $forumJson->factions)
                && $factionService->mayInFaction((int) $player->id, $code, 'showForum')){

                return true;
            }
        }

        return false;
    }

    public static function check_access($player, $forumJson){

        if(!self::may_access($player, $forumJson)){

            exit('Accès refusé');
        }
    }

    /** Forum access, plus recipients only when the topic is a missive. */
    public static function check_topic_access($player, $forumJson, $topJson): void{

        if(!self::may_read_topic($player, $forumJson, $topJson)){

            exit('Accès refusé');
        }
    }

    /** The forum's access, and a missive's recipients only. */
    public static function may_read_topic($player, $forumJson, $topJson): bool{

        return self::may_access($player, $forumJson)
            && ($topJson->forum_id != 'Missives' || self::may_read_missive($player, $topJson));
    }

    /** Recipients only, and never through a character played in their place. */
    public static function check_missive_access($player, $topJson): void{

        if(!self::may_read_missive($player, $topJson)){

            exit('Accès refusé');
        }
    }

    public static function may_read_missive($player, $topJson): bool{

        return in_array($player->id, self::get_top_dest($topJson)) && !(($player->id > 0) && ($player->id != $_SESSION['originalPlayerId']));
    }

    public static function put_topic($player, $forumJson, $title, $text){

        $topicId = round(microtime(true) * 1000);

        $path = 'datas/private/forum/topics/'. $topicId .'.json';

        if(file_exists($path)){
            exit('topic file already exists, please retry');
        }

        $data = (object) array(

            "name"=>$topicId,

            "title"=>$title,

            "author"=>$player->id,

            "forum_id"=>$forumJson->name,

            "last"=>(object) array("author"=>"", "time"=>0),

            "posts"=>array()
        );

        $data = Json::encode($data);

        Json::write_json($path, $data);


        $topJson = json()->decode('forum', 'topics/'. $topicId);


        // create post
        self::put_post($player, $topJson, $text);

        //self::put_last_author($player, $topJson);


        return $topJson;
    }

    public static function put_post($player, $topJson, $text){

        $postId = round(microtime(true) * 1000);

        $path = 'datas/private/forum/posts/'. $postId .'.json';

        if(file_exists($path)){
            exit('post file already exists, please retry');
        }

        $data = (object) array(

            "name"=>$postId,

            "author"=>$player->id,

            "top_id"=>$topJson->name,

            "last_update_date"=>time(),

            "text"=>$text
        );

        $data = Json::encode($data);

        Json::write_json($path, $data);
        
        $forumJson = json()->decode('forum', 'forums/' . $topJson->forum_id);

        if($topJson->forum_id != 'Missives' && $forumJson->category_id != 'HRP'){
            $reputation = new ReputationService();
            $reputation->add((int) $player->id, $reputation->perPost());
            $player->refresh_data();
            Forum::put_keywords($postId, $text);
        }
        


        self::add_post_in_topic($postId, $topJson);
        return $postId;
    }


    public static function put_reward(int $playerId): void{


        $reward = (new ReputationSettingsService())->drawRewardTier();

        $path = 'img/ui/forum/rewards/';

        $directory = File::get_random_directory($path);

        $url = $path .'/'. $directory .'/'. $reward['tier'] .'.png';


        $values = array(
            'from_player_id'=>$playerId,
            'to_player_id'=>$playerId,
            'img'=>$url,
            'pr'=>$reward['pr']
        );

        $db = new Db();

        $db->insert('players_forum_rewards', $values);
    }


    public static function put_last_author($player, $topJson){


        $path = 'datas/private/forum/topics/'. $topJson->name .'.json';

        $topJson->last->author = $player->id;
        $topJson->last->time = $topJson->name;

        $data = Json::encode($topJson);

        Json::write_json($path, $data);
    }


    public static function add_post_in_topic($name, $topJson){


        $path = 'datas/private/forum/topics/'. $topJson->name .'.json';

        $topJson->posts[] = (object) array('name'=>$name);


        $postJson = json()->decode('forum/posts', $name);


        $topJson->last = (object) array("author"=>$postJson->author, "time"=>$name);


        $data = Json::encode($topJson);

        Json::write_json($path, $data);

    }


    public static function add_topic_in_forum($name, $forumJson){


        $path = 'datas/private/forum/forums/'. $forumJson->name .'.json';

        $forumJson->topics[] = (object) array('name'=>$name);

        $data = Json::encode($forumJson);

        Json::write_json($path, $data);
    }


    public static function get_top_dest($topJson){


        $db = new Db();

        $sql = 'SELECT player_id FROM players_forum_missives WHERE name = ?';

        $res = $db->exe($sql, $topJson->name);

        $destTbl = array();

        while($row = $res->fetch_object()){


            $destTbl[] = $row->player_id;
        }

        return $destTbl;
    }


    /** A recipient outside the sender's factions brings their faction's animateur along. */
    public static function add_faction_animateur(Player $player, Player $dest, object $topJson, array $destTbl): void
    {
        $sameFaction = $player->data->faction == $dest->data->faction
            || ($player->data->secretFaction != '' && $player->data->secretFaction == $dest->data->secretFaction);
        if ($sameFaction) {
            return;
        }

        $animateur = (new FactionService())->getFactionData($dest->data->faction)?->animateur;
        if (!empty($animateur)) {
            self::add_dest($player, $animateur, $topJson, $destTbl);
        }
    }

    public static function add_dest($player,$dest, $topJson, $destTbl=false){


        if(is_numeric($dest)){
            $dest = PlayerFactory::legacy((int) $dest);
        }else if(is_string($dest)){
            $dest = PlayerFactory::legacyByName($dest);
            if($dest === null){
                return 'error dest unknown';
            }
        }

        $dest->get_data(false);

        if(!$destTbl){

            $destTbl = self::get_top_dest($topJson);
        }


        if(in_array($dest->id, $destTbl)){

            return 'error already in dest';
        }

        $player->get_data(false);


        if(
            !$player->check_missive_permission($dest)
        ){

            return 'error dest forbidden';

        }


        $db = new Db();

        $values = array('player_id'=>$dest->id, 'name'=>$topJson->name);

        $db->insert('players_forum_missives', $values);
        $destTbl[] = $dest->id;
    }


    public static function remove_dest($dest, $topJson, $destTbl=false){


        if(!$destTbl){

            $destTbl = self::get_top_dest($topJson);
        }


        if(in_array($dest, $destTbl)){


            $dest = PlayerFactory::legacy((int) $dest);

            $db = new Db();

            $values = array('player_id'=>$dest->id, 'name'=>$topJson->name);

            $db->delete('players_forum_missives', $values);
        }
    }


    public static function extract_keywords($content) {


        // Convertir en minuscule et retirer la ponctuation
        $content = strtolower($content);
         //suprimer les balise bbcode avant la supression de la ponctiation (inclue les [ et ])
        $content = preg_replace('/\[(\/?)(b|i|u|url|img|quote|code|size|color|list|\*|spoiler)(=[^\]]+)?\]/i', '', $content);
        $content = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $content);
        $content = preg_replace('/[\r\n]+/', ' ', $content); // Remplacer les sauts de ligne par des espaces
       
        // Séparer les mots et retirer les doublons
        $words = array_unique(explode(' ', $content));

        // Liste de mots vides (stop words) exhaustive
        $stopWords = [
            'au', 'aux', 'avec', 'ce', 'ces', 'dans', 'de', 'des', 'du', 'elle', 'en', 'et', 'eux', 'il', 'je', 'la', 'le',
            'leur', 'lui', 'ma', 'mais', 'me', 'même', 'mes', 'moi', 'mon', 'ne', 'nos', 'notre', 'nous', 'on', 'ou', 'par',
            'pas', 'pour', 'qu', 'que', 'qui', 'sa', 'se', 'ses', 'son', 'sur', 'ta', 'te', 'tes', 'toi', 'ton', 'tu', 'un',
            'une', 'vos', 'votre', 'vous', 'c\'', 'd\'', 'j\'', 'l\'', 'à', 'm\'', 'n\'', 's\'', 't\'', 'y', 'été', 'étée',
            'étées', 'étés', 'étant', 'suis', 'es', 'est', 'sommes', 'êtes', 'sont', 'serai', 'seras', 'sera', 'serons', 'serez',
            'seront', 'serais', 'serait', 'serions', 'seriez', 'seraient', 'étais', 'était', 'étions', 'étiez', 'étaient', 'fus',
            'fut', 'fûmes', 'fûtes', 'furent', 'sois', 'soit', 'soyons', 'soyez', 'soient', 'fusse', 'fusses', 'fût', 'fussions',
            'fussiez', 'fussent', 'ayant', 'eu', 'eue', 'eues', 'eus', 'ai', 'as', 'avons', 'avez', 'ont', 'aurai', 'auras',
            'aura', 'aurons', 'aurez', 'auront', 'aurais', 'aurait', 'aurions', 'auriez', 'auraient', 'avais', 'avait', 'avions',
            'aviez', 'avaient', 'eut', 'eûmes', 'eûtes', 'eurent', 'aie', 'aies', 'ait', 'ayons', 'ayez', 'aient', 'eusse',
            'eusses', 'eût', 'eussions', 'eussiez', 'eussent', 'ceci', 'cela', 'celà', 'cet', 'cette', 'ici', 'ils', 'les',
            'leurs', 'quel', 'quels', 'quelle', 'quelles', 'sans', 'soi'
        ];


        // Retirer les mots vides (stop words) et les mots ne contenant qu'une lettre ou un chiffre
        $keywords = array_filter($words, function($word) use ($stopWords) {
            return !in_array($word, $stopWords) && mb_strlen($word) > 1;
        });

        return $keywords;
    }


    public static function put_keywords($postName, $text, $deleteBefore=false){


        $db = new Db();


        if($deleteBefore){


            // edit : delte before
            $values = array('postName'=>$postName);

            $db->delete('forums_keywords', $values);
        }


        // Extraire les mots-clés du message
        $keywords = self::extract_keywords($text);


        foreach ($keywords as $e) {


            $values = array(
                'name'=>$e,
                'postName'=>$postName
            );

            $db->insert('forums_keywords', $values);
        }
    }


    public static function search($keywords) : array {


        $return = array();

        $values = self::extract_keywords($keywords);

        if(empty($values)){
            exit('Aucun mot-clé valide fourni pour la recherche. Vos mot-clés doivent être formés d\'au moins 2 charactères.');
        }
        
        $db = new Db();

        $sql = '
        SELECT
        postName
        FROM
        forums_keywords
        WHERE
        name IN('. Db::print_in($values) .')
        GROUP BY
        postName
        LIMIT 30
        ';

        $res = $db->exe($sql, $values);

        while($row = $res->fetch_object()){


            $return[] = $row->postName;
        }

        return $return;
    }
}
