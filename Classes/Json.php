<?php
namespace Classes;

use App\Simulation\SimulationGuard;

class Json{
    public ?string $id = null;
    private $paths;
    public function decode($type, $name){


        // A name built from request input must not climb out of datas/.
        if(str_contains($type . $name, '..')){

            return false;
        }

        // id
        $this->id = $name;

        // path
        $path = dirname(__FILE__) .'/../datas/public/'. $type .'/'. $name .'.json';

        // not public
        if(!file_exists($path)){

            // private
            $path = dirname(__FILE__) .'/../datas/private/'. $type .'/'. $name .'.json';
        }

        // already decoded?
        if(!empty($this->paths[$path])){

            return $this->paths[$path];
        }

        // check if exists
        if(!file_exists($path)){

            return false;
        }

        // open
        $str = file_get_contents($path);

        $str = removeComments($str);

        // error not json
        if(!$this->isJson($str)){

            return false;
        }

        // decode
        $json = json_decode($str);

        // store decoded path
        $this->paths[$path] = $json;

        return $json;
    }


    public function isJson($string) {
        json_decode($string);
        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * Invalide le cache de décodage d'un fichier — à appeler après l'avoir
     * réécrit dans la même requête, sinon decode() rend l'ancien contenu.
     */
    public function forget($type, $name){

        foreach(['public', 'private'] as $visibility){

            unset($this->paths[dirname(__FILE__) .'/../datas/'. $visibility .'/'. $type .'/'. $name .'.json']);
        }
    }


    public static function create_json($path){
        // A simulation must not touch the filesystem (see SimulationGuard / Db::exe).
        if (SimulationGuard::isActive()) {
            return;
        }
        $myfile = fopen(dirname(__FILE__) .'/../'. $path, "w") or die("Unable to open file!");
        fwrite($myfile, '{"id":"new"}');
        fclose($myfile);
    }


    public static function write_json($path, $data){
        if (SimulationGuard::isActive()) {
            return;
        }
        $myfile = fopen(dirname(__FILE__) .'/../'. $path, "w") or die("Unable to open file!");
        fwrite($myfile, $data);
        fclose($myfile);
    }


    public static function encode($data){
        return json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);
    }
}
