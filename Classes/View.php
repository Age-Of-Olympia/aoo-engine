<?php
namespace Classes;

use App\Enum\CoordType;

class View{

    /**
     * Side of one board tile, in pixels. Every screen measure of the
     * board derives from it — change the UI scale here, nowhere else.
     */
    public const TILE_PX = 50;

    /**
     * Shows through see-through ground (the sky) and tiles. The same in every
     * theme: the grey of the old-school page, which the maps were drawn on.
     */
    private const BOARD_BACKGROUND = '#b5b5b5';

    /**
     * Width of the fade on an element's open side, as a fraction of the
     * tile. An element bordered by a cell without the same element fades
     * out on that side, so a lake ends in a soft shore, not a square.
     */
    private const ELEMENT_EDGE_FADE = 0.3;

    /** Width of the cross-fade between the two halves of an elbow, as a fraction of the tile. */
    private const ELBOW_BLEND = 0.3;

    /**
     * Family of an element: its name up to the first underscore. Elements
     * of one family join edge to edge (eau, eau_cascade); any
     * other neighbour is an edge to fade toward.
     */
    public static function elementFamily(string $name): string
    {
        return explode('_', $name, 2)[0];
    }

    /**
     * Where a cell's element fades, as a bitmask. Sides: 1 north, 2 east,
     * 4 south, 8 west, open when the neighbour there is not of the same
     * family. Corners: 16 NE, 32 SE, 64 SW, 128 NW, set on the inside of a
     * bend — the diagonal cell is open while both sides around it are
     * filled — so the soft margins of the two branches meet round the
     * corner instead of leaving a square notch.
     */
    public static function elementEdgeBits(array $elementAt, int $x, int $y, string $name): int
    {
        $family = self::elementFamily($name);
        $has = function(int $dx, int $dy) use ($elementAt, $x, $y, $family): bool {
            $there = $elementAt[($x + $dx) .','. ($y + $dy)] ?? null;
            return $there !== null && self::elementFamily($there) === $family;
        };

        $bits = 0;
        foreach([[0, 1, 1], [1, 0, 2], [0, -1, 4], [-1, 0, 8]] as [$dx, $dy, $bit]){

            if(!$has($dx, $dy)){

                $bits |= $bit;
            }
        }
        foreach([[1, 1, 16], [1, -1, 32], [-1, -1, 64], [-1, 1, 128]] as [$dx, $dy, $bit]){

            if(!$has($dx, $dy) && $has($dx, 0) && $has(0, $dy)){

                $bits |= $bit;
            }
        }

        return $bits;
    }

    /**
     * One mask per pattern, in the cell's own units (0..TILE_PX), applied
     * inside the cell's nested svg so its content, shifted or not, does
     * not change it: white shows, a black-to-clear gradient on each open
     * side and a radial one on each inside corner fade the image out
     * there. Overlaps multiply.
     *
     * @param list<int> $patterns bitmasks from elementEdgeBits(), non-zero
     */
    public static function elementEdgeDefs(array $patterns): string
    {
        $t = self::TILE_PX;
        $f = self::ELEMENT_EDGE_FADE * $t;
        $sides = [
            1 => 'x1="0" y1="0" x2="0" y2="'. $t .'"',
            2 => 'x1="'. $t .'" y1="0" x2="0" y2="0"',
            4 => 'x1="0" y1="'. $t .'" x2="0" y2="0"',
            8 => 'x1="0" y1="0" x2="'. $t .'" y2="0"',
        ];
        $corners = [16 => 'cx="'. $t .'" cy="0"', 32 => 'cx="'. $t .'" cy="'. $t .'"', 64 => 'cx="0" cy="'. $t .'"', 128 => 'cx="0" cy="0"'];
        $defs = '<defs>';
        foreach($sides as $bit => $axis){

            $defs .= '<linearGradient id="elem-fade-'. $bit .'" gradientUnits="userSpaceOnUse" '. $axis .'>'
                . '<stop offset="0" stop-color="#000"/><stop offset="'. self::ELEMENT_EDGE_FADE .'" stop-color="#000" stop-opacity="0"/></linearGradient>';
        }
        foreach($corners as $bit => $centre){

            $defs .= '<radialGradient id="elem-fade-'. $bit .'" gradientUnits="userSpaceOnUse" '. $centre .' r="'. $f .'">'
                . '<stop offset="0" stop-color="#000"/><stop offset="1" stop-color="#000" stop-opacity="0"/></radialGradient>';
        }
        foreach(array_unique(array_filter($patterns)) as $bits){

            $defs .= '<mask id="elem-edge-'. $bits .'" maskUnits="userSpaceOnUse" x="0" y="0" width="'. $t .'" height="'. $t .'">'
                . '<rect width="'. $t .'" height="'. $t .'" fill="#fff"/>';
            foreach(array_keys($sides + $corners) as $bit){

                if($bits & $bit){

                    $defs .= '<rect width="'. $t .'" height="'. $t .'" fill="url(#elem-fade-'. $bit .')"/>';
                }
            }
            $defs .= '</mask>';
        }

        return $defs .'</defs>';
    }
    /**
     * Sides of a cell joined to a neighbour of its family, by side. A
     * straight run joins two opposite sides, an elbow two sides at a right
     * angle.
     *
     * @param array<string, string> $elementAt element name by "x,y"
     * @return array<string, string> side => "x,y" of the neighbour
     */
    private static function joinedSides(array $elementAt, int $x, int $y, string $family): array
    {
        $joined = [];
        foreach(['N' => [0, 1], 'E' => [1, 0], 'S' => [0, -1], 'W' => [-1, 0]] as $side => [$dx, $dy]){

            $key = ($x + $dx) .','. ($y + $dy);
            if(isset($elementAt[$key]) && self::elementFamily($elementAt[$key]) === $family){

                $joined[$side] = $key;
            }
        }

        return $joined;
    }

    /**
     * Axis rotations of every cell of a family, by "x,y": the rotation
     * its path's straight runs use vertically ('v') and horizontally
     * ('h'). A path is the set of cells joined side to side; a cell
     * joined north and south gives its path the vertical rotation, one
     * joined east and west the horizontal one. A missing axis is the
     * other turned a quarter; a path with no straight run gets 0 and 90.
     *
     * @param array<string, string> $elementAt  element name by "x,y"
     * @param array<string, int>    $rotationAt element rotation by "x,y"
     * @return array<string, array{v: int, h: int}>
     */
    public static function elementAxes(array $elementAt, array $rotationAt, string $family): array
    {
        $axesAt = [];
        foreach(array_keys($elementAt) as $start){

            if(isset($axesAt[$start]) || self::elementFamily($elementAt[$start]) !== $family){
                continue;
            }
            // Walk the path from here, collecting its straight runs
            $path = [$start => true];
            $queue = [$start];
            $axes = [];
            while($queue !== []){

                $key = array_shift($queue);
                [$x, $y] = explode(',', $key);
                $joined = self::joinedSides($elementAt, (int) $x, (int) $y, $family);
                if(isset($joined['N'], $joined['S'])){
                    $axes['v'] ??= (int) ($rotationAt[$key] ?? 0);
                }
                if(isset($joined['E'], $joined['W'])){
                    $axes['h'] ??= (int) ($rotationAt[$key] ?? 0);
                }
                foreach($joined as $next){
                    if(!isset($path[$next])){
                        $path[$next] = true;
                        $queue[] = $next;
                    }
                }
            }
            $axes['v'] ??= isset($axes['h']) ? ($axes['h'] + 270) % 360 : 0;
            $axes['h'] ??= ($axes['v'] + 90) % 360;
            foreach(array_keys($path) as $key){
                $axesAt[$key] = $axes;
            }
        }

        return $axesAt;
    }

    /**
     * The two halves of a bend, or null when the cell is not one.
     *
     * A thin bend is a cell with exactly two neighbours of its family at a
     * right angle and nothing in the corner between them. A two-wide flow
     * bends on two cells: the outer corner, whose corner is filled but
     * whose both runs continue one cell further (the top of a wide fall
     * has one run that stops, and stays straight), and the inner corner,
     * a cell joined on all four sides with exactly one empty diagonal.
     *
     * Each half faces one side: a straight run there gives the half its
     * own rotation, so the flow enters and leaves the bend exactly as
     * painted; anything else gives it the path's rotation on that axis
     * (elementAxes). The bend cell's own rotation does not count.
     *
     * @param array<string, string>                $elementAt  element name by "x,y"
     * @param array<string, int>                   $rotationAt element rotation by "x,y"
     * @param array<string, array{v: int, h: int}> $axesAt     from elementAxes()
     * @return list<array{side: string, rotation: int, clip: string}>|null
     */
    public static function elementElbow(array $elementAt, array $rotationAt, array $axesAt, int $x, int $y, string $name): ?array
    {
        $family = self::elementFamily($name);
        $delta = ['N' => [0, 1], 'E' => [1, 0], 'S' => [0, -1], 'W' => [-1, 0]];
        $has = fn(int $dx, int $dy): bool => isset($elementAt[($x + $dx) .','. ($y + $dy)])
            && self::elementFamily($elementAt[($x + $dx) .','. ($y + $dy)]) === $family;
        $continues = fn(string $side): bool => $has(2 * $delta[$side][0], 2 * $delta[$side][1]);
        $joined = self::joinedSides($elementAt, $x, $y, $family);

        if(count($joined) === 2 && !isset($joined['N'], $joined['S']) && !isset($joined['E'], $joined['W'])){

            // Thin bend, or the outer corner of a wide one: the corner between the two sides
            [$cornerV, $cornerH] = [isset($joined['N']) ? 'N' : 'S', isset($joined['E']) ? 'E' : 'W'];
            $sides = [$cornerV, $cornerH];
            if($has($delta[$cornerH][0], $delta[$cornerV][1]) && !($continues($cornerV) && $continues($cornerH))){

                return null;
            }
        }
        elseif(count($joined) === 4){

            // Inner corner of a wide bend: one empty diagonal, one run leaving per axis
            $empty = [];
            foreach(['N', 'S'] as $v){
                foreach(['E', 'W'] as $h){
                    if(!$has($delta[$h][0], $delta[$v][1])){
                        $empty[] = [$v, $h];
                    }
                }
            }
            if(count($empty) !== 1 || $continues('N') === $continues('S') || $continues('E') === $continues('W')){

                return null;
            }
            [$cornerV, $cornerH] = $empty[0];
            $sides = [$continues('N') ? 'N' : 'S', $continues('E') ? 'E' : 'W'];
        }
        else{

            return null;
        }

        // The mitre runs through that corner; the outer corner is the opposite one
        $outer = ($cornerV === 'N' ? 'S' : 'N') . ($cornerH === 'E' ? 'W' : 'E');
        /* The vertical half is drawn whole, the horizontal one over it through a
         * soft ramp: nothing is ever half-transparent, so the joint shows
         * neither a light band nor a line. */
        usort($sides, fn(string $a, string $b): int => (int) ($a === 'E' || $a === 'W') <=> (int) ($b === 'E' || $b === 'W'));
        $halves = [];
        foreach($sides as $side){

            $key = ($x + $delta[$side][0]) .','. ($y + $delta[$side][1]);
            $there = self::joinedSides($elementAt, $x + $delta[$side][0], $y + $delta[$side][1], $family);
            $straight = isset($there['N'], $there['S']) || isset($there['E'], $there['W']);
            $axis = $side === 'N' || $side === 'S' ? 'v' : 'h';
            $halves[] = [
                'side'     => $side,
                'rotation' => $straight ? (int) ($rotationAt[$key] ?? 0) : ($axesAt[$x .','. $y][$axis] ?? ($axis === 'v' ? 0 : 90)),
                'clip'     => $axis === 'h' ? 'elem-half-'. $side . $outer : '',
            ];
        }

        return $halves;
    }

    /**
     * Masks for the horizontal half of a bend, in the cell's own units:
     * opaque on its side, fading out across a band centred on the mitre.
     * It is drawn over the whole vertical half, so the joint is a soft
     * cross-fade with full opacity everywhere.
     *
     * @param list<string> $ids mask ids from elementElbow()
     */
    public static function elementHalfDefs(array $ids): string
    {
        $t = self::TILE_PX;
        $band = self::ELBOW_BLEND / 2;
        $corner = ['NW' => [0, 0], 'NE' => [$t, 0], 'SE' => [$t, $t], 'SW' => [0, $t]];
        $opposite = ['NW' => 'SE', 'NE' => 'SW', 'SE' => 'NW', 'SW' => 'NE'];
        $edge = ['N' => ['NW', 'NE'], 'E' => ['NE', 'SE'], 'S' => ['SW', 'SE'], 'W' => ['NW', 'SW']];
        $defs = '';
        foreach(array_unique(array_filter($ids)) as $id){

            [$side, $outer] = [substr($id, 10, 1), substr($id, 11)];
            // The half's own corner: the edge's corner that is not the inner one
            $inner = $opposite[$outer];
            $own = $edge[$side][0] === $inner ? $edge[$side][1] : $edge[$side][0];
            [$x1, $y1] = $corner[$own];
            [$x2, $y2] = $corner[$opposite[$own]];
            $defs .= '<mask id="'. $id .'" maskUnits="userSpaceOnUse" x="0" y="0" width="'. $t .'" height="'. $t .'">'
                . '<linearGradient id="'. $id .'-g" gradientUnits="userSpaceOnUse" x1="'. $x1 .'" y1="'. $y1 .'" x2="'. $x2 .'" y2="'. $y2 .'">'
                . '<stop offset="'. (0.5 - $band) .'" stop-color="#fff"/><stop offset="'. (0.5 + $band) .'" stop-color="#000"/></linearGradient>'
                . '<rect width="'. $t .'" height="'. $t .'" fill="url(#'. $id .'-g)"/></mask>';
        }

        return $defs === '' ? '' : '<defs>'. $defs .'</defs>';
    }

    /**
     * The native axis a texture flows along: 'y' for a vertical drift or
     * no drift at all, 'x' for a horizontal one, null for a diagonal one.
     * Read once per file from the composer settings an SVG carries; a
     * raster does not flow and counts as 'y'.
     */
    public static function textureFlowAxis(string $img): ?string
    {
        $anim = \App\View\AnimatedLayersView::composerParams($img)['anim'] ?? '';

        return ['drift_h' => 'x', 'drift_d' => null][$anim] ?? 'y';
    }

    /**
     * Phase of one cell along its texture's flow, in tile units: 0, or
     * half a period. Half the cells of a band are shifted so the same
     * texture does not repeat stamp-like. The choice hangs on the
     * coordinate perpendicular to the flow, so cells that follow each
     * other along it share the shift and the seams stay continuous; a
     * shifted cell is drawn twice, the period wrapping inside it.
     */
    public static function cellPhase(?string $flowAxis, int $rotation, int $x, int $y): float
    {
        if($flowAxis === null){

            return 0;
        }
        // The native flow lands on screen y when the cell is not turned a quarter
        $key = (($flowAxis === 'y') xor ($rotation % 180 !== 0)) ? $x : $y;

        return ((abs($key * 2654435761) >> 12) & 1) ? 0.5 : 0;
    }

    /**
     * Image of a layer tile by name, first format found in the catalog's
     * precedence order (TileCatalogService::IMAGE_EXTENSIONS); the png path
     * when none exists, so a missing image stays visible as a broken tile.
     * Memoised: one stat per name per board.
     */
    public static function layerImage(string $dir, string $name): string
    {
        static $found = [];

        $key = $dir .'/'. $name;
        if(!isset($found[$key])){

            $found[$key] = 'img/'. $key .'.png';
            foreach(\App\Service\TileCatalogService::IMAGE_EXTENSIONS as $ext){

                if(file_exists('img/'. $key .'.'. $ext)){

                    $found[$key] = 'img/'. $key .'.'. $ext;
                    break;
                }
            }
        }

        return $found[$key];
    }

    private $coords; // Coordonnées de la vue
    private $p; // Portée de la vue
    private $tiled; // Indique si la vue est dans l'éditeur de map
    private $inSight; // Coordonnées des objets dans le champ de vision
    private $inSightId; // id de ces coordonnées
    /** @var array<int, object> the cells one step beyond sight, coords id => row */
    private array $ring = [];
    /** Structure types drawn on the ring, with the public layers (tiles, elements, roads, scenery) */
    private const RING_ENTITY_TYPES = '"building", "resource"';
    private $useTbl; // array qui permettra d'augmenter le z-level des images
    private array $editorTopTbl = []; // editor only: triggers and dialogs, repeated above everything
    /** @var list<array{id:int, name:string, family:string, image:string, x:int, y:int, w:int, h:int}> */
    private $sceneryFigures = []; // scenery drawn whole, across its footprint
    private $options; // player->get_options()
    private $playerId; // ID du joueur pour qui la vue est générée
    private $fullCoordsOnCases; // data-coords-full sur les cases (éditeur + admins)
    private $footW = 1; // the viewer's footprint, in tiles — a 2×2
    private $footH = 1; // building senses from its whole box


    function __construct($coords, $p, $tiled=false, $options=array(), $playerId=null){


        $this->coords = $coords;
        $this->p = $p;
        $this->tiled = $tiled;

        // Use provided playerId or fall back to session
        $this->playerId = $playerId ?? ($_SESSION['playerId'] ?? null);

        /* A multi-cell viewer SENSES from its whole footprint: the zone
         * is the footprint's box grown by p, not a square around the
         * anchor cell. The origin cell stays (x-p, y+p) — the box only
         * gains columns rightward and rows downward, where a figure
         * extends — so every screen transform below holds unchanged. */
        $this->footW = 1;
        $this->footH = 1;
        if($this->playerId !== null){

            $db = new Db();
            $res = $db->exe('SELECT race FROM players WHERE id = ?', [(int) $this->playerId]);
            $race = ($res && ($row = $res->fetch_object())) ? (string) $row->race : '';
            $foot = self::typeFootprints()[$race] ?? null;

            if($foot !== null){

                $this->footW = $foot->width();
                $this->footH = $foot->height();
            }
        }

        $this->inSight = array();
        $this->inSightId = array();
        View::get_coords_id_arround($this->inSight, $this->inSightId, $coords, $p, $this->footW - 1, $this->footH - 1);

        /* The ring one step beyond sight, drawn outside the board so a step
         * slides real ground in before the server answers. Public layers
         * only: what stands or lies there (characters, items, plants,
         * footprints) stays unsent until it comes into sight. */
        if(!$tiled){

            $around = array();
            $aroundId = array();
            View::get_coords_id_arround($around, $aroundId, $coords, $p + 1, $this->footW - 1, $this->footH - 1);
            $this->ring = array_diff_key($around, $this->inSight);
        }

        $this->useTbl = array();
        $this->options = $options;

        /* Coordonnées complètes x,y,z,plan sur chaque case : l'éditeur
         * de map en a besoin pour ses outils, et les admins en jeu pour
         * l'outil clic droit (format directement collable en console). */
        $this->fullCoordsOnCases = $tiled || in_array('isAdmin', $options);
    }
   
    /**
     * The full cells show their material, one pattern and one
     * path per material. One cell wider than the sight, like the ring a
     * step slides in. The editor shows the painted ones only: a cell left
     * to its biome must look unpainted.
     *
     * @return array<string, string> the cells drawn, "x,y" => material code
     */
    private function echoMaterials(): array
    {
        $area = [
            'xMin' => $this->coords->x - $this->p - 1, 'xMax' => $this->coords->x + $this->p + $this->footW,
            'yMin' => $this->coords->y - $this->p - $this->footH, 'yMax' => $this->coords->y + $this->p + 1,
        ];
        $materials = new \App\Service\Map\MaterialService();
        [$plan, $z] = [(string) $this->coords->plan, (int) $this->coords->z];
        $codes = $this->tiled ? $materials->paintedIn($plan, $z, $area) : $materials->codesIn($plan, $z, $area);
        $cells = array_map(static fn (string $cell): array => array_map('intval', explode(',', $cell)), array_keys($codes));
        $codes = array_intersect_key($codes, (new \App\Service\Map\SolidGroundService())->fullAmong($plan, $z, $cells));

        $squares = [];
        foreach ($codes as $cell => $code) {
            [$x, $y] = explode(',', $cell);
            $squares[$code][] = 'M'. (((int) $x - $this->coords->x + $this->p) * self::TILE_PX)
                .' '. (($this->coords->y - (int) $y + $this->p) * self::TILE_PX)
                .'h'. self::TILE_PX .'v'. self::TILE_PX .'h-'. self::TILE_PX .'z';
        }
        foreach (array_keys($squares) as $i => $code) {
            $image = self::layerImage(\App\Service\Map\MaterialService::LAYER, (string) $code);
            if (!file_exists($image)) {
                continue;
            }
            echo '<defs><pattern id="material-'. $i .'" patternUnits="userSpaceOnUse" width="'. self::TILE_PX .'" height="'. self::TILE_PX .'">'
                .'<image href="'. htmlspecialchars($image, ENT_QUOTES) .'" width="'. self::TILE_PX .'" height="'. self::TILE_PX .'"/></pattern></defs>'
                .'<path d="'. implode('', $squares[$code]) .'" fill="url(#material-'. $i .')"/>';
        }

        return $codes;
    }

    /**
     * Builds the class attribute, or nothing when the list is empty. Single
     * composition point: an element can never carry two class attributes.
     *
     * @param array<int, string> $classes
     */
    private static function class_attr(array $classes): string
    {
        $classes = array_values(array_unique(array_filter($classes)));

        return $classes ? ' class="'. implode(' ', $classes) .'"' : '';
    }

    //outCoords && $outCoordsId are passed by reference initialized is resposability of caller
    // extraX/extraY widen the box rightward and downward for a multi-cell viewer
    public static function get_coords_id_arround(&$outCoords,&$outCoordsId,$coords,$p,$extraX=0,$extraY=0){
        $minX = $coords->x - $p;
        $maxX = $coords->x + $p + $extraX;
        $minY = $coords->y - $p - $extraY;
        $maxY = $coords->y + $p;

        $sql = '
        SELECT id, x, y, shade FROM coords
        WHERE x BETWEEN ? AND ?
        AND y BETWEEN ? AND ?
        AND z = ?
        AND plan = ?
        ';

        $db = new Db();

        $res = $db->exe($sql, [
            $minX,
            $maxX,
            $minY,
            $maxY,
            $coords->z,
            $coords->plan
        ]);

        while($row = $res->fetch_object()){
            if(isset($outCoords))
                $outCoords[$row->id] = $row;
            if(isset($outCoordsId))
                $outCoordsId[] = $row->id;
        }

    }


    public function get_view(){


        $classTransparent = array();


        ob_start();


        $sizeW = (($this->p * 2) + $this->footW) * self::TILE_PX;
        $sizeH = (($this->p * 2) + $this->footH) * self::TILE_PX;


        $planJson = plans()->read($this->coords->plan);

        $weathers = new \App\Service\Map\WeatherService();
        // Weather of the zone the viewer stands in, set by the render loop
        $zoneWeather = null;

        // Load invisible players to filter them from view
        $invisiblePlayers = array();
        $db = new Db();
        $invisibleSQL = "SELECT player_id FROM `players_options` WHERE name='invisibleMode'";
        $resInvisible = $db->exe($invisibleSQL);
        while($row = $resInvisible->fetch_object()){
            $invisiblePlayers[$row->player_id] = true;
        }

        $tile = (!empty($planJson->bg)) ? $planJson->bg : 'img/tiles/'. $this->coords->plan .'.webp';

        if(!file_exists($tile)){

            $tile = 'img/tiles/'. $this->coords->plan .'.png';
        }

        if($this->coords->z < 0){

            $tile = 'img/tiles/underground.webp';
        }
        elseif($this->coords->z > 0){

            $tile = 'img/tiles/sky.webp';
        }


        echo '
        <div id="view">
        <div id="svg-container" style="display:block;">
        <?xml version="1.0" encoding="UTF-8" standalone="no"?>
        <svg
            xmlns="http://www.w3.org/2000/svg"
            xmlns:xlink="http://www.w3.org/1999/xlink" version="1.1"
            viewBox="0 0 '. $sizeW .' '. $sizeH .'"
            
            id="svg-view"

            width="100%"
            height="100%"

            style="max-width: '. $sizeW .'px; background: '. self::BOARD_BACKGROUND .';"

            class="box-shadow"
            >
            ';

            /* Le sol ENTRE dans le SVG, au lieu d'être une
             * background-image CSS posée sur lui.
             *
             * En CSS, la texture se répétait à sa taille en PIXELS : elle
             * ne suivait donc ni le zoom ni le défilement du damier, qui
             * eux vivent dans le viewBox. Au pincement, les cases
             * grandissaient pendant que le sol restait fin et se
             * contentait de se répéter davantage. En <pattern>, la
             * texture est exprimée dans les mêmes unités que le reste :
             * elle suit tout, sans une ligne de JavaScript pour la
             * recaler.
             *
             * La taille du motif est celle de l'IMAGE, pas une constante :
             * les tuiles de sol n'ont pas toutes le même format — gaia
             * fait 500 (dix cases), underground et sky en font 50. La
             * figer aurait changé l\'échelle du décor selon le plan. */
            // A missing ground image leaves the board's plain background: an SVG
            // <image> that fails is drawn broken by Chrome.
            if(file_exists($tile)){

                $tileSize = @getimagesize($tile);
                $tileW = ($tileSize[0] ?? 0) ?: self::TILE_PX;
                $tileH = ($tileSize[1] ?? 0) ?: self::TILE_PX;

                /* Débordement large : buildMapRulers (js/hud.js) agrandit le
                 * viewBox pour loger les coordonnées en marge, et cette marge
                 * était peinte par le fond CSS. Le rectangle la couvre donc
                 * aussi ; ce qui dépasse est écrêté par le viewBox, sans coût. */
                echo '
                <defs>
                    <pattern id="ground-pattern" patternUnits="userSpaceOnUse"
                             width="'. $tileW .'" height="'. $tileH .'">
                        <image href="'. $tile .'" xlink:href="'. $tile .'"
                               width="'. $tileW .'" height="'. $tileH .'" />
                    </pattern>
                </defs>
                <rect x="-200" y="-200" width="'. ($sizeW + 400) .'" height="'. ($sizeH + 400) .'"
                      fill="url(#ground-pattern)" />
                ';
            }


            /* Above the surface, the levels below show through the empty cells:
             * drawn over this level's floors, under everything else (the draw
             * loop echoes it once the floors are done). */
            $lowerView = new \App\View\LowerLevelView();
            $lowerLayer = $this->tiled ? '' : $lowerView->render($this->coords, (int) $this->p, (int) ($this->p * 2 + $this->footW), (int) ($this->p * 2 + $this->footH), $this->playerId === null ? null : (int) $this->playerId);
            // The same levels as planes for the projection view, drawn after the board
            $levelPlanes = $this->tiled ? '' : $lowerView->planes($this->coords, (int) $this->p, (int) ($this->p * 2 + $this->footW), (int) ($this->p * 2 + $this->footH), $this->playerId === null ? null : (int) $this->playerId);

            // Cells full of a material, over whatever ground is under them
            $full = $this->echoMaterials();

            $tiledSql = '';
            $inSightIdImploded = implode(',', $this->inSightId);
            $ringIds = array_keys($this->ring);
            $ringIdImploded = $ringIds === [] ? '0' : implode(',', $ringIds);
            $publicIdImploded = implode(',', array_merge($this->inSightId, $ringIds));

            /* Which element each cell in sight carries, to fade an element
             * on the sides where its neighbour is not the same one — and
             * the angle a tile or element was placed at, by layer. */
            $elementAt = [];
            $rotationAt = [];
            $edgePatterns = [];
            $halfClips = [];
            $axesByFamily = [];
            $elementImages = new \App\Service\MapElementService();
            $resPlaced = $db->exe(
                'SELECT "elements" AS layer, name, coords_id, rotation FROM map_elements WHERE coords_id IN ('. $publicIdImploded .')
                 UNION ALL
                 SELECT "tiles", name, coords_id, rotation FROM map_tiles WHERE rotation <> 0 AND coords_id IN ('. $publicIdImploded .')'
            );
            while($placed = $resPlaced->fetch_object()){

                $cell = $this->inSight[$placed->coords_id] ?? $this->ring[$placed->coords_id];
                if($placed->layer === 'elements'){
                    $elementAt[$cell->x .','. $cell->y] = $placed->name;
                }
                $rotationAt[$placed->layer][$cell->x .','. $cell->y] = (int) $placed->rotation;
            }

            /* Les cases infranchissables, telles que le serveur les refusera.
             *
             * Le damier ne portait jusqu'ici que le seul cas indevinable par
             * le client — les déclencheurs `forbidden`, absents du DOM en jeu
             * normal — et laissait `js/blocked-tiles.js` RECONSTITUER le reste
             * à partir des calques dessinés : une image de ressource ici, une
             * image de joueur là. Deux prédicats de plus, en JavaScript,
             * capables de contredire `go.php` ; ils se contredisaient déjà
             * entre eux, `js/view.js` écartant les structures traversables que
             * `js/blocked-tiles.js` comptait.
             *
             * Le verdict est désormais demandé à celui qui refuse le pas, pour
             * tout le champ de vision d'un coup. Le client ne déduit plus, il
             * lit `data-blocked`. */
            $blockedCoordsXY = [];
            if (!empty($this->inSightId)) {
                $occupancy = new \App\Service\Map\TileOccupancyService();
                $refusals = $occupancy->blockedForStep(
                    array_map('intval', $this->inSightId),
                    (int) $this->playerId,
                    \App\Service\Map\TileOccupancyService::charactersVisibleOn($planJson ?: null)
                );

                foreach (array_keys($refusals) as $blockedId) {
                    if (isset($this->inSight[$blockedId])) {
                        $blockedCoordsXY[$this->inSight[$blockedId]->x .','. $this->inSight[$blockedId]->y] = true;
                    }
                }
            }

            /* Les entités en vue, en UNE requête.
             *
             * La boucle de rendu ne lit d'un occupant que son type, son
             * avatar, sa race et son nom. Elle montait pourtant un objet
             * Player complet PAR LIGNE — caracs, options, effets, inventaire
             * — soit autant d'hydratations que d'occupants à l'écran, à
             * chaque rendu de damier. Sur la fenêtre la plus dense de
             * fort_turok, 428 occupants. */
            /* Les PNJ apparus pour la session de tutoriel en cours.
             *
             * Le damier les marque `.tutorial-enemy`, la prise sur laquelle
             * les étapes accrochent leur surlignage. Il les reconnaissait au
             * NOM — « Âme d'entraînement » —, c'est-à-dire à un libellé
             * d'affichage que l'administration du tutoriel peut changer :
             * renommer le PNJ éteignait le surlignage, sans erreur ni trace.
             *
             * Une requête, et seulement pendant un tutoriel : hors session,
             * getSessionEnemyIds() rend un tableau vide sans toucher la base. */
            $tutorialEnemyIds = \App\Tutorial\TutorialHelper::getSessionEnemyIds();

            $entitiesInSight = [];
            if (!empty($this->inSightId)) {
                /* Ce qui TRAÎNE n'est pas une figure : le damier le montre déjà
                 * par le repère de bourse de la case, comme toute la ferraille
                 * au sol. Le dessiner en plus donnerait deux objets là où il
                 * n'y en a qu'un. */
                $resEntities = (new Db())->exe('
                    SELECT p.id, p.name, p.player_type, p.avatar, p.race, b.build_state
                    FROM players p
                    LEFT JOIN buildings b ON b.player_id = p.id
                    WHERE (p.coords_id IN ('. $inSightIdImploded .')
                        OR (p.coords_id IN ('. $ringIdImploded .') AND p.player_type IN ('. self::RING_ENTITY_TYPES .')))
                    AND p.player_type NOT IN ("scenery", "plant", "route")
                    AND p.slot <> "dropped"
                ');
                while ($rowE = $resEntities->fetch_object()) {
                    $entitiesInSight[(int) $rowE->id] = $rowE;
                }
            }

            /* Whole scenery: one figure per entity, and the cells it takes
             * over from the piece rows.
             *
             * Not in the editor. Tiled works a piece at a time — pieces are
             * erased, named and placed one cell at a time there — so laying a
             * single image over the rows an animator is dragging would blind
             * them to their own work. */
            $sceneryCovered = [];
            $this->sceneryFigures = [];

            /* Elements stack by the level of their type (sheet, trace,
             * volume): 97.01 to 97.03, still under plants (97.5). */
            $elementDepth = (new \App\Service\MapElementService())->depthSql('name');

            if (!$this->tiled && !empty($this->inSightId)) {
                $inSight = (new \App\Service\Map\SceneryFiguresInSight())->forWindow(
                    array_map('intval', array_merge($this->inSightId, $ringIds))
                );

                $this->sceneryFigures = $inSight['figures'];
                $sceneryCovered = $inSight['covered'];
            }

            // Safety check: if no coords in sight, skip the query
            if (empty($this->inSightId)) {
                error_log("[View] No coords found in sight for current position - skipping map elements query");
                echo '</svg>';
                return;
            }

            if($this->tiled){

                // only for tiled

                $tiledSql = '
                UNION

                SELECT
                id, name, coords_id,
                "triggers" AS whichTable,
                200 AS tableOrder
                FROM
                map_triggers
                WHERE
                coords_id IN ('. $inSightIdImploded .')

                UNION

                SELECT
                id, name, coords_id,
                "dialogs" AS whichTable,
                300 AS tableOrder
                FROM
                map_dialogs
                WHERE
                coords_id IN ('. $inSightIdImploded .')
                ';
            }


            $sql = '
            SELECT
            id, name, coords_id,
            "tiles" AS whichTable,
            93 AS tableOrder
            FROM
            map_tiles
            WHERE
            coords_id IN ('. $publicIdImploded .')

            UNION

            /* Items and dropped bags sit ABOVE elements, plants and roads
               (97.6) — a bag lying on a road must stay visible — and under
               the marks and the characters. */
            SELECT
            MIN(id) AS id, MIN(name) AS name, coords_id,
            "items" AS whichTable,
            97.7 AS tableOrder
            FROM
            map_items
            WHERE
            coords_id IN ('. $inSightIdImploded .')
            GROUP BY coords_id

            UNION

            SELECT
            MIN(id) AS id, "bourse" AS name, coords_id,
            "items" AS whichTable,
            97.7 AS tableOrder
            FROM
            players
            WHERE
            slot = "dropped"
            AND
            coords_id IN ('. $inSightIdImploded .')
            GROUP BY coords_id

            UNION

            SELECT
            id, name, coords_id,
            "elements" AS whichTable,
            97 + ('. $elementDepth .') / 100 AS tableOrder
            FROM
            map_elements
            WHERE
            coords_id IN ('. $publicIdImploded .')
            
            UNION

            /* Les plantes sont des ENTITÉS, et le damier ignore ce détail :
               elles gardent leur couche et leur profondeur — 97.5, donc SOUS le
               personnage, puisque une fleur se marche dessus. Le nom vient de
               `race` : le sprite se déduit du TYPE (img/plants/…), quand `name`
               porte le libellé de exemplaire posé. */
            SELECT
            id, race AS name, coords_id,
            "plants" AS whichTable,
            97.5 AS tableOrder
            FROM
            players
            WHERE
            coords_id IN ('. $inSightIdImploded .')
            AND player_type = "plant"

            UNION

            /* Roads are ENTITIES now, and the board ignores that detail: they
               keep their layer and their depth — 97.6, so UNDER the character,
               since a road is walked on. The name comes from `race`, as for
               plants: the sprite follows the TYPE (img/routes/...). Mind the
               quotes here — this SQL lives in a single-quoted PHP string. */
            SELECT
            id, race AS name, coords_id,
            "routes" AS whichTable,
            97.6 AS tableOrder
            FROM
            players
            WHERE
            coords_id IN ('. $publicIdImploded .')
            AND player_type = "route"

            UNION

            /* Marks — footsteps, the flag — sit above every ground layer
               and under the characters. */
            SELECT
            id, name, coords_id,
            "marks" AS whichTable,
            97.9 AS tableOrder
            FROM
            map_marks
            WHERE
            coords_id IN ('. $inSightIdImploded .')

            UNION

            SELECT
            id, name, coords_id,
            "players" AS whichTable,
            /* Characters first, then the structures of the layer: a building
             * hides whoever stands on its passable cells, as scenery does. */
            IF(player_type IN ("real", "tutorial", "npc") OR player_type IS NULL, 98, 98.5) AS tableOrder
            FROM
            players
            WHERE
            coords_id IN ('. $inSightIdImploded .')
            /* Scenery has its own pass, after the loop, at its own depth.
             * Letting it through here would draw it twice — and at 98, so
             * UNDER the resources and without its footprint: one 50x50 image
             * on its anchor cell alone. This filter stays. */
            AND player_type NOT IN ("scenery", "plant")

            UNION

            SELECT
            id, name, coords_id,
            "players" AS whichTable,
            98.5 AS tableOrder
            FROM
            players
            WHERE
            coords_id IN ('. $ringIdImploded .')
            AND player_type IN ('. self::RING_ENTITY_TYPES .')

            UNION

            SELECT
            id, name, coords_id,
            "foregrounds" AS whichTable,
            100 AS tableOrder
            FROM
            map_foregrounds
            WHERE
            coords_id IN ('. $publicIdImploded .')
            /* Minus the cells of a figure already drawn whole. Excluded per
             * FIGURE, not per "an entity holds this cell": scenery that does
             * NOT draw whole — a single cell, or no composed picture yet —
             * has to keep its pieces, or it would vanish. */
            '. ($sceneryCovered === [] ? '' : 'AND coords_id NOT IN ('. implode(',', array_keys($sceneryCovered)) .')') .'

            UNION

            /* Les suivants — l\'étal du marchand, le double d\'illusion.
             * Ils se dessinent comme du décor et à la même profondeur, mais
             * ils n\'en sont plus : ils appartiennent à un personnage, ils le
             * suivent, et ils s\'en vont avec lui. Les ranger dans
             * map_foregrounds les rendait indiscernables des décors posés par
             * un animateur — 19 marchands de la carte n\'appartiennent à
             * personne — et un suivant retiré emportait parfois l\'un d\'eux. */
            SELECT
            id, name, coords_id,
            "foregrounds" AS whichTable,
            100 AS tableOrder
            FROM
            players_followers
            WHERE
            coords_id IN ('. $inSightIdImploded .')

            '. $tiledSql .'

            ORDER BY
            tableOrder,
            CASE WHEN whichTable = "elements" THEN name ELSE "" END
            ';


            $db = new Db();

            $res = $db->exe($sql);

            /* Animated images, one layer per image instead of one per cell,
             * collected per table and drawn where that table's rows end:
             * rows come sorted by depth, so the stacking holds. Elements get
             * one group per level, so a still element of a higher level
             * stands over an animated one below; the three groups are always
             * there, in place, for the HUD to swap after an action. */
            $layers = null;
            $elementLevelsDone = 0;
            $closeElementLevels = function (int $upTo) use (&$elementLevelsDone): void {
                for ($level = $elementLevelsDone + 1; $level <= $upTo; $level++) {
                    echo (new \App\View\AnimatedLayersView('elements-'. $level))->render();
                }
                $elementLevelsDone = max($elementLevelsDone, $upTo);
            };

            while($row = $res->fetch_object()){

                $level = $row->whichTable === 'elements' ? (int) round(((float) $row->tableOrder - 97) * 100) : 0;
                $layerKey = $level > 0 ? 'elements-'. $level : $row->whichTable;

                if($layers === null || $layers->table !== $layerKey){

                    echo $layers?->render() ?? '';
                    if ($row->whichTable !== 'tiles' && $lowerLayer !== '') {
                        echo $lowerLayer;
                        $lowerLayer = '';
                    }
                    if ($level > 0) {
                        $closeElementLevels($level - 1);
                        $elementLevelsDone = $level;
                    } elseif ($elementLevelsDone > 0) {
                        $closeElementLevels(\App\Service\MapElementService::DEPTH_VOLUME);
                    }
                    $layers = new \App\View\AnimatedLayersView($layerKey);
                }


                $id = $row->whichTable . $row->id;


                $coords = $this->inSight[$row->coords_id] ?? $this->ring[$row->coords_id];

                /* A weather mark is never drawn on its cell (the editor
                 * excepted, where the mapper must see it): the one under
                 * the viewer picks the mask laid over the whole board. */
                if(!$this->tiled && $row->whichTable == 'marks' && str_starts_with($row->name, \App\Service\Map\WeatherService::MARK_PREFIX)){

                    if($coords->x == $this->coords->x && $coords->y == $this->coords->y){

                        $zoneWeather = $weathers->byMark($row->name);
                    }

                    continue;
                }


                // What lies under a material shows once dug; the editor keeps the water in view, to clean it up
                if(isset($full[$coords->x .','. $coords->y]) && in_array($row->whichTable, $this->tiled ? ['tiles'] : ['tiles', 'elements', 'items'], true)){

                    continue;
                }

                $x = $coords->x;
                $y = $coords->y;


                $x = ($x - $this->coords->x + $this->p) * self::TILE_PX;
                $y = (-$y + $this->coords->y + $this->p) * self::TILE_PX;

                /* One sprite may span several tiles: a 2×2 édifice covers
                 * its whole box. Screen y inverts game y, so the ORIGIN row
                 * is already the top-left of the box. */
                $spanW = self::TILE_PX;
                $spanH = self::TILE_PX;

                // A tile or element placed turned is drawn turned about its cell centre
                $angle = $rotationAt[$row->whichTable][$coords->x .','. $coords->y] ?? 0;
                $cx = floor($x) + self::TILE_PX / 2;
                $cy = floor($y) + self::TILE_PX / 2;
                $turn = $angle ? ' transform="rotate('. $angle .' '. $cx .' '. $cy .')"' : '';


                // La couche resources garde ses images dans img/walls
                // (dépôt d'assets + avatars copiés en base — voir
                // TiledMapService::layerImageDir)
                $imgDir = $row->whichTable == 'resources' ? 'walls' : $row->whichTable;
                $img = self::layerImage($imgDir, $row->name);

                // Classes carried by this cell's image, reset with $img on every row.
                $imgClasses = [];


                if($row->whichTable == 'items'){


                    $img = 'img/tiles/loot.png';
                }

                elseif($row->whichTable == 'players'){

                    /* Une SEULE requête pour toutes les entités en vue (voir
                     * $entitiesInSight plus haut), au lieu d'un objet Player
                     * complet hydraté par ligne.
                     *
                     * La boucle ne lit que cinq champs — type, avatar, race,
                     * nom, id — là où PlayerFactory::legacy()->get_data()
                     * montait tout le personnage : caracs, options, effets,
                     * inventaire. À 428 occupants dans la fenêtre la plus
                     * dense de fort_turok, c'était 428 hydratations par rendu
                     * de damier. */
                    $entity = $entitiesInSight[(int) $row->id] ?? null;

                    if($entity === null){

                        /* Ligne apparue entre les deux requêtes : on la saute
                         * plutôt que de la dessiner à moitié. */
                        continue;
                    }

                    // Les structures (bâtiments, objets uniques) font partie du
                    // décor, comme les murs : toujours visibles, même quand la
                    // visibilité des joueurs est coupée (plans isolés, tutoriel).
                    $isStructure = \App\Enum\EntityCategory::fromPlayerType($entity->player_type ?? null)->isStructure();

                    // Skip invisible players (except when viewing your own character)
                    if (!$isStructure && $row->id != $this->playerId && isset($invisiblePlayers[$row->id])) {
                        continue;
                    }

                    // Les joueurs normaux sont soumis aux règles de visibilité
                    if (!$isStructure && $this->playerId > 0) {
                        // Masquer les autres joueurs si :
                        // 1. Le JSON du plan n'existe pas OU
                        // 2. Le JSON du plan existe et player_visibility est explicitement défini sur false
                        if ((!$planJson || (isset($planJson->player_visibility) && $planJson->player_visibility === false))
                            && $row->id > 0 && $row->id != $this->playerId) {
                            continue;
                        }
                    }
                    // Les PNJs peuvent voir tout le monde, sans restriction de visibilité

                    $img = $entity->avatar;

                    /* Avatar figé en base à la CONVERSION : quand elle a tourné
                     * sans img/ (le déploiement exécute les migrations depuis
                     * le checkout git), il est resté vide — 10 539 bâtiments
                     * sur 13 549 en production — et les murs convertis
                     * s'affichaient en initiales « Mu ».
                     *
                     * Le rendu se contente de RÉSOUDRE le visuel manquant. Il
                     * ne répare plus la ligne : réparer était un UPDATE et une
                     * purge de cache déclenchés depuis un chemin de lecture,
                     * pour chaque structure encore vide, à chaque affichage de
                     * carte. La réparation durable est
                     * `building repair-avatars` en console, qui fait
                     * exactement le même calcul, une fois. */
                    if($isStructure && (empty($img) || !file_exists($img))){

                        $img = ((string) ($entity->player_type ?? '') === 'item')
                            ? self::boardExemplarSprite((string) $entity->race, (string) $entity->name)
                            : self::structureSprite((string) $entity->race, (string) $entity->name);
                    }

                    /* Any entity spans its type's cut-out — a character race
                     * declared 2×2 is drawn as large as the édifice it rivals. */
                    $footprint = self::typeFootprints()[(string) $entity->race] ?? null;

                    if($footprint !== null && !$footprint->isSingleCell()){

                        $spanW = self::TILE_PX * $footprint->width();
                        $spanH = self::TILE_PX * $footprint->height();

                        /* Drawn like a scenery figure when its type is cut in
                         * pieces: the sprite stitched from them, in the folder
                         * of its kind. Without pieces, the single picture
                         * above stretches over the box. */
                        $img = (new \App\Service\Map\EntitySpriteService())->spriteOf((string) $entity->race) ?? $img;
                    }

                    // A building still being raised shows the site, whatever it will become.
                    if(($entity->build_state ?? null) === \App\Entity\BuildingDetails::STATE_CONSTRUCTION){

                        $img = \App\Service\BuildingService::siteImage($footprint !== null && !$footprint->isSingleCell());
                    }

                    /* La bordure de race dit d'un coup d'œil À QUI on a
                     * affaire : elle a du sens sur un personnage, moins sur
                     * un mur ou un coffre, où elle encombre le décor. Elle
                     * reste donc toujours posée sur les personnages, PNJ
                     * compris, et devient facultative sur le reste. */
                    /* Not on the ring: the border is a clickable .case */
                    $raceHintApplies = in_array('raceHint', $this->options)
                        && !isset($this->ring[$row->coords_id])
                        && !($isStructure && in_array('hideStructureBorders', $this->options));

                    if($raceHintApplies){


                        $raceBgColor = \App\Service\RaceService::getRaceColor($entity->race);


                        if(in_array('raceHintMax', $this->options)){

                            $style = 'fill: '. $raceBgColor;
                        }

                        else{

                            $style = 'fill: transparent; stroke-width: 5; stroke: '. $raceBgColor;
                        }


                        // The id lets the HUD move the border with its character.
                        echo '
                        <rect
                            id="'. $id .'-race"
                            class="case"

                            x="' . $x . '"
                            y="' . $y . '"

                            width="'. $spanW .'"
                            height="'. $spanH .'"

                            style="'. $style .'"
                            />
                        ';
                    }
                }

                elseif($row->whichTable == 'foregrounds'){


                    $this->useTbl[] = $id;
                }

                elseif($row->whichTable == 'triggers' || $row->whichTable == 'dialogs'){

                    $this->editorTopTbl[] = $id;
                }


                // transparent gradient
                if(!empty($classTransparent[$x .','. $y]) && $row->whichTable != 'tiles'){

                    // Never written into $img: a quote injected in the URL would
                    // give elements with their own class two class attributes,
                    // fatal in strict XML (SVG read alone or through <img>).
                    $imgClasses[] = 'transparent-gradient';
                }


                if($row->whichTable == 'elements' || $row->whichTable == 'marks'){


                    // webp textures (water, footprints) are opaque frames meant to show the ground through
                    $e = str_ends_with($img, '.webp') ? '0.5' : '1';
                    $opacity = $row->whichTable == 'elements' ? $elementImages->opacityOf($row->name) : null;
                    if($opacity !== null){
                        $e = (string) ($opacity / 100);
                    }

                    /* An element fades on its open sides. The mask goes on
                     * a group AROUND the turned image: on the image itself
                     * it would turn with it and fade the wrong sides. */
                    $edgeMask = '';
                    $edgeBits = 0;
                    $flowAxis = null;
                    // One drawing per cell, or two clipped halves at an elbow
                    $halves = [['turn' => $angle, 'clip' => '', 'clipId' => '']];
                    // A non-fluid type is drawn cell by cell: no fade, no elbow, no phase shift
                    if($row->whichTable == 'elements' && $elementImages->isFluid($row->name)){

                        $flowAxis = self::textureFlowAxis($img);

                        $edgeBits = self::elementEdgeBits($elementAt, (int) $coords->x, (int) $coords->y, $row->name);
                        $edgeMask = $edgeBits ? ' mask="url(#elem-edge-'. $edgeBits .')"' : '';
                        $edgePatterns[$edgeBits] = $edgeBits;

                        $family = self::elementFamily($row->name);
                        $axesByFamily[$family] ??= self::elementAxes($elementAt, $rotationAt['elements'] ?? [], $family);
                        $elbow = self::elementElbow($elementAt, $rotationAt['elements'] ?? [], $axesByFamily[$family], (int) $coords->x, (int) $coords->y, $row->name);
                        if($elbow !== null){

                            $halves = [];
                            foreach($elbow as $half){

                                if($half['clip']){
                                    $halfClips[$half['clip']] = $half['clip'];
                                }
                                $halves[] = ['turn' => $half['rotation'], 'clip' => $half['clip'] ? ' mask="url(#'. $half['clip'] .')"' : '', 'clipId' => $half['clip']];
                            }
                        }
                    }

                    // One image per element or mark ($img, by format precedence); an animated one goes to the layers
                    $layered = file_exists($img) && \App\View\AnimatedLayersView::animates($img);

                    // Scenery layers do not get transparent-gradient; drop
                    // this reset to apply it to them.
                    $imgClasses = [];

                    if($layered){

                        foreach($halves as $half){

                            $phase = self::cellPhase($flowAxis, (int) $half['turn'], (int) $coords->x, (int) $coords->y);
                            $shift = $flowAxis === 'x' ? [$phase * self::TILE_PX, 0] : [0, $phase * self::TILE_PX];
                            $layers->add($img, (float) $e, (int) $half['turn'], $shift, (int) floor($x), (int) floor($y), $edgeBits, $half['clipId']);
                        }
                    }
                    elseif(file_exists($img) && $row->whichTable == 'elements'){

                        /* An element cell is a nested svg: it clips its content, so a
                         * shifted texture wraps inside the cell with no clip-path defs. */
                        echo '<svg x="'. floor($x) .'" y="'. floor($y) .'" width="'. self::TILE_PX .'" height="'. self::TILE_PX .'" style="opacity: '. $e .';" pointer-events="none">'
                            . ($edgeMask ? '<g'. $edgeMask .'>' : '');
                        foreach($halves as $half){

                            $rotate = $half['turn'] ? 'rotate('. $half['turn'] .' '. (self::TILE_PX / 2) .' '. (self::TILE_PX / 2) .')' : '';
                            $phase = self::cellPhase($flowAxis, (int) $half['turn'], (int) $coords->x, (int) $coords->y);
                            $shifts = $phase ? [$phase * self::TILE_PX, ($phase - 1) * self::TILE_PX] : [0];
                            echo ($half['clip'] ? '<g'. $half['clip'] .'>' : '');
                            foreach($shifts as $shift){

                                $slide = $shift ? ($flowAxis === 'x' ? 'translate('. $shift .',0)' : 'translate(0,'. $shift .')') : '';
                                $transform = trim($rotate .' '. $slide);
                                echo '<image width="'. self::TILE_PX .'" height="'. self::TILE_PX .'" data-table="elements" data-coords="'. $coords->x .','. $coords->y .'" href="'. $img .'"'
                                    . self::class_attr($imgClasses) . ($transform ? ' transform="'. $transform .'"' : '') .'/>';
                            }
                            echo ($half['clip'] ? '</g>' : '');
                        }
                        echo ($edgeMask ? '</g>' : '') .'</svg>';
                    }
                    elseif(file_exists($img)){

                        echo '
                        <image

                            width="'. self::TILE_PX .'"
                            height="'. self::TILE_PX .'"

                            data-table="'. $row->whichTable .'"
                            data-coords="'. $coords->x .','. $coords->y .'"

                            x="'. floor($x) .'"
                            y="'. floor($y) .'"

                            style="opacity: '. $e .';"
                            pointer-events="none"

                            href="'. $img .'"
                            '. self::class_attr($imgClasses) . $turn .'
                            />
                        ';
                    }


                    if($row->whichTable == 'elements'){
                        $classTransparent[$x .','. $y] = 'transparent-gradient';
                    }
                }

                /* An animated ground tile, plant or road (a composed ground,
                 * an animated sprite): into its table's layers, like the
                 * elements. Wider sprites and characters keep their cells. */
                elseif(in_array($row->whichTable, ['tiles', 'plants', 'routes'], true)
                    && $spanW === self::TILE_PX && $spanH === self::TILE_PX
                    && \App\View\AnimatedLayersView::animates($img)){

                    $layers->add($img, 1.0, (int) $angle, [0, 0], (int) floor($x), (int) floor($y), 0, '');
                }

                else{

                    // default


                    $isCurrentPlayer = ($row->whichTable == 'players' && $row->id == $this->playerId);
                    $isTutorialEnemy = ($row->whichTable == 'players'
                        && isset($tutorialEnemyIds[(int) $row->id]));

                    if($row->whichTable == 'players'){

                        // Shadow image — decorative only. .avatar-shadow CSS
                        // shrinks this to 35x35 with a -5/14 offset. Tutorial
                        // markers (#current-player-avatar, .tutorial-enemy,
                        // .current-player) live on the FULL-size avatar
                        // below so highlight padding computes against the
                        // actual 50x50 tile rect and stays symmetric.
                        echo '
                        <image

                            id="'. $id .'-shadow"

                            width="'. $spanW .'"
                            height="'. $spanH .'"

                            data-table="'. $row->whichTable .'"
                            data-coords="'. $coords->x .','. $coords->y .'"

                            x="'. floor($x) .'"
                            y="'. floor($y) .'"

                            href="'. $img .'"

                            '. self::class_attr(array_merge($imgClasses, ['avatar-shadow'])) .'
                            />
                        ';
                    }


                    // Full-size avatar (50x50, no offsets). All tutorial
                    // selectors target this so highlights stay aligned.
                    // A spanned sprite fills its box even when not square.
                    $spanAttr = ($spanW !== self::TILE_PX || $spanH !== self::TILE_PX) ? ' preserveAspectRatio="none"' : '';
                    $avatarClasses = $imgClasses;
                    if ($isCurrentPlayer) {
                        $avatarClasses[] = 'current-player';
                    }
                    if ($isTutorialEnemy) {
                        $avatarClasses[] = 'tutorial-enemy';
                    }
                    $avatarClassAttr = self::class_attr($avatarClasses);

                    echo '
                    <image

                        id="'. ($isCurrentPlayer ? 'current-player-avatar' : $id) .'"

                        width="'. $spanW .'"
                        height="'. $spanH .'"

                        data-table="'. $row->whichTable .'"
                        data-coords="'. $coords->x .','. $coords->y .'"

                        x="'. floor($x) .'"
                        y="'. floor($y) .'"

                        href="'. $img .'"'. $avatarClassAttr . $spanAttr . $turn .'
                        />
                    ';
                }

            }


            echo $layers?->render() ?? '';
            echo $lowerLayer;
            if ($elementLevelsDone > 0) {
                $closeElementLevels(\App\Service\MapElementService::DEPTH_VOLUME);
            }


            // uses
            foreach($this->useTbl as $e){

                echo '<use xlink:href="#'. $e .'" />';
            }


            /* Scenery, drawn whole across its footprint.
             *
             * Deliberately outside the loop above: that loop is written for
             * 50x50 tiles — a transparent gradient injected into the href, an
             * avatar shadow CSS pins to 35px, a race border on one cell. A
             * three-cell figure would not survive it.
             *
             * Painting here is painting at depth 100: the highest the query
             * reaches in play mode, so scenery covers characters and the
             * `cover` role keeps hiding whoever stands behind. */
            foreach($this->sceneryFigures as $figure){

                $fx = ($figure['x'] - $this->coords->x + $this->p) * self::TILE_PX;
                $fy = (-$figure['y'] + $this->coords->y + $this->p) * self::TILE_PX;

                echo '
                    <image
                    id="scenery'. (int) $figure['id'] .'"
                    data-table="scenery"
                    data-entity="'. (int) $figure['id'] .'"
                    width="'. ($figure['w'] * self::TILE_PX) .'"
                    height="'. ($figure['h'] * self::TILE_PX) .'"
                    x="'. floor($fx) .'"
                    y="'. floor($fy) .'"
                    preserveAspectRatio="none"
                    href="'. $figure['image'] .'"
                    />
                ';
            }


            /* L'assombrissement des cases, en UN rectangle par case.
             *
             * `ombre` etait un decor : un PNG noir uni a 5,5 % d'opacite, que
             * les animateurs posaient PLUSIEURS FOIS sur la meme case pour
             * foncer davantage — un degrade peint a la main, sur cinq niveaux,
             * et 82 % des lignes de `map_foregrounds`.
             *
             * L'empilement est devenu une intensite (`coords.shade`), et ce
             * qu'un niveau VAUT a l'ecran se regle PAR PLAN — une grotte se
             * veut plus sombre qu'une plaine (CellShadeService, cascade plan
             * → tableau de bord → defaut). Separer le niveau de son rendu
             * permet de changer l'apparence des ombres sans reprendre les
             * cases qui en portent une.
             *
             * Le rendu reste fidele au pixel pres : N calques d'opacite `a`
             * donnent `1-(1-a)^N`, qu'un seul rectangle porte aussi bien que
             * N images. Les cases les plus sombres passent de cinq elements
             * a un.
             *
             * Dessine APRES les entites, comme le decor l'etait (couche 100,
             * au-dessus des joueurs en 98) : l'ombre couvre ce qui s'y tient. */
            $shadeService = new \App\Service\CellShadeService();
            $shadeConfig = $shadeService->forPlan($this->coords->plan);
            $shadeColor = $shadeConfig['color'];

            foreach($this->inSight + $this->ring as $row){

                $level = (int) ($row->shade ?? 0);

                if($level < 1){

                    continue;
                }

                $opacity = $shadeService->opacityOnPlan($this->coords->plan, $level);

                $sx = ($row->x - $this->coords->x + $this->p) * self::TILE_PX;
                $sy = ($this->coords->y - $row->y + $this->p) * self::TILE_PX;

                echo '
                <rect
                    class="cell-shade"
                    x="'. $sx .'"
                    y="'. $sy .'"
                    width="'. self::TILE_PX .'"
                    height="'. self::TILE_PX .'"
                    fill="'. $shadeColor .'"
                    fill-opacity="'. $opacity .'"
                    pointer-events="none"
                    />
                ';
            }


            /* Editor only: triggers and dialogs are never drawn in play, so
             * nothing may hide them — scenery repeated above, shade included. */
            foreach($this->editorTopTbl as $e){

                echo '<use xlink:href="#'. $e .'" />';
            }


            // go cases
            $coordsArround = View::get_coords_arround($this->coords, 1);


            /* The grid is one pattern over the box, not one image per cell:
             * Firefox redraws every image of the board SVG on each frame
             * something in it animates (the arrow's blink, the gear). */
            if(!in_array('hideGrid', $this->options)){

                echo '<defs><pattern id="view-grid" width="'. self::TILE_PX .'" height="'. self::TILE_PX .'" patternUnits="userSpaceOnUse">'
                    . '<image href="img/ui/view/grid.webp" width="'. self::TILE_PX .'" height="'. self::TILE_PX .'" /></pattern></defs>'
                    /* One cell wider on every side when the ring is drawn */
                    . '<rect' . ($this->ring === [] ? '' : ' x="-'. self::TILE_PX .'" y="-'. self::TILE_PX .'"')
                    . ' width="'. (($this->p*2 + $this->footW + ($this->ring === [] ? 0 : 2)) * self::TILE_PX) .'"'
                    . ' height="'. (($this->p*2 + $this->footH + ($this->ring === [] ? 0 : 2)) * self::TILE_PX) .'"'
                    . ' fill="url(#view-grid)" pointer-events="none"'. $lowerView->gridMask() .' />';
            }

            // clickable cases — the box carries the viewer's footprint
            for ($i = 0; $i < $this->p*2 + $this->footW; $i++) {

                for ($j = 0; $j < $this->p*2 + $this->footH; $j++) {


                    $coordX = $i + $this->coords->x - $this->p;
                    $coordY = -$j + $this->coords->y + $this->p;

                    $x = $i * self::TILE_PX;
                    $y = $j * self::TILE_PX;

                    $goCase = '';

                    if(in_array($coordX .','. $coordY, $coordsArround)){


                        $goCase = 'go';
                    }

                    $blockedAttr = isset($blockedCoordsXY[$coordX .','. $coordY])
                        ? ' data-blocked="1"'
                        : '';

                    echo '
                    <rect
                        class="case '. $goCase .'"
                        data-coords="'. $coordX .','. $coordY .'"'. $blockedAttr;

                        if($this->fullCoordsOnCases){
                            echo ' data-coords-full="'. $coordX .','. $coordY .','.$this->coords->z.','.$this->coords->plan.'"';
                        }

                        echo ' x="' . $x . '"
                        y="' . $y . '"

                        width="'. self::TILE_PX .'"
                        height="'. self::TILE_PX .'"

                        fill="transparent"
                        />
                    ';
                }
            }


            // go button
            echo '
            <rect
                data-coords=""
                id="go-rect"

                x="'. self::TILE_PX .'"
                y="'. self::TILE_PX .'"

                width="'. self::TILE_PX .'"
                height="'. self::TILE_PX .'"

                fill="green"
                style="opacity: 0.3; display: none;"
                />
            ';

            echo '
            <image
                id="go-img"

                x="'. self::TILE_PX .'"
                y="30"

                style="opacity: 0.8; display: none; pointer-events: none;"
                href="img/ui/view/arrow.webp"
                />
            ';

            // destroy button
            echo '
            <rect
                data-coords=""
                id="destroy-rect"

                x="'. self::TILE_PX .'"
                y="'. self::TILE_PX .'"

                width="'. self::TILE_PX .'"
                height="'. self::TILE_PX .'"

                fill="red"
                style="opacity: 0.3; display: none;"
                />
            ';

            echo '
            <image
                id="destroy-img"

                x="'. self::TILE_PX .'"
                y="30"

                style="opacity: 0.8; display: none; pointer-events: none; filter: hue-rotate(-100deg); z-index: 100;"
                href="img/ui/view/arrow.webp"
                />
            ';

            // Mask references resolve wherever the defs sit in the document
            echo self::elementEdgeDefs(array_values($edgePatterns)) . self::elementHalfDefs(array_values($halfClips)) .'
        </svg>
        ';

        // A mark's weather wins over the biome's, which wins over the plan's; none underground.
        $weather = $this->coords->z < 0 ? null : ($zoneWeather ?? $weathers->over($this->coords, $planJson->weather ?? null, (int) $this->playerId));

        if($weather !== null){

            // Read by js/hud.js when no cell is selected, even with the image turned off
            echo '<span id="board-weather" hidden>'. htmlspecialchars($weather['label'], ENT_QUOTES) .'</span>';

            if(!in_array('noMask', $this->options)){

                echo '
                <div
                    class="view-mask"
                    style="overflow: hidden; max-width:'. $sizeW .'px; max-height:'. $sizeH .'px; "
                    >'. \App\View\WeatherView::render($weather) .'</div>
                ';
            }
        }

        // The projection view's planes, read by js/hud.js when the player tilts the board
        echo $levelPlanes;

        echo '
        </div>
        </div>
        ';


        // scroll middle of view overflow
        echo '
        <script>
        document.addEventListener("DOMContentLoaded", function() {
            var scrollableDiv = document.getElementById("view");
            scrollableDiv.scrollLeft = (scrollableDiv.scrollWidth - scrollableDiv.clientWidth) / 2;
        });
        </script>
        ';


        return Str::minify(ob_get_clean());
    }


    // STATIC

    public static function get_coords_arround($coords, $p,CoordType $coordType=CoordType::XY,string $separator=','){


        $return = array();

        for ($i = 0; $i < $p*2+1; $i++) {

            for ($j = 0; $j < $p*2+1; $j++) {


                $coordX = $i + $coords->x - $p;
                $coordY = -$j + $coords->y + $p;
                switch ($coordType) {
                    case CoordType::XY:
                        $return[] = $coordX . $separator . $coordY;
                        break;
                    
                    case CoordType::XYZPLAN:
                        $return[] = $coordX . $separator . $coordY . $separator . $coords->z . $separator . $coords->plan;
                        break;
                }
                
            }
        }

        return $return;
    }


    public static function get_coords_taken($coords){

        $sql = '
        SELECT
        x, y, p.race, p.player_type
        FROM
        coords AS c
        INNER JOIN
        players AS p
        ON
        p.coords_id = c.id
        WHERE
        z = ?
        AND
        plan = ?

        UNION

        SELECT
        x, y, NULL, NULL
        FROM
        coords AS c
        INNER JOIN
        map_triggers AS p
        ON
        p.coords_id = c.id
        WHERE
        z = ?
        AND
        plan = ?
        ';

        $db = new Db();

        $res = $db->exe($sql, array($coords->z, $coords->plan, $coords->z, $coords->plan));

        $coordsTaken = array($coords->x .','. $coords->y);

        $occupancy = new \App\Service\Map\TileOccupancyService();

        while($row = $res->fetch_object()){

            /* A trigger has no race; an entity one walks through does not take the tile. */
            if($row->race !== null && !$occupancy->fillsForLanding($row->race, $row->player_type)){

                continue;
            }

            $coordsTaken[] = $row->x .','. $row->y;
        }

        return $coordsTaken;
    }

    public static function get_coords_id($goCoords){

        /* A cell's id never changes: one lookup per cell and request, kept
         * while nothing writes to coords (tests purge whole plans). */
        static $ids = [];
        static $readAtWrites = -1;
        if ($readAtWrites !== \App\Database\QueryCounter::writesTo('coords')) {
            $ids = [];
            $readAtWrites = \App\Database\QueryCounter::writesTo('coords');
        }
        $key = isset($goCoords->x, $goCoords->y, $goCoords->z, $goCoords->plan)
            ? $goCoords->x .','. $goCoords->y .','. $goCoords->z .','. $goCoords->plan
            : null;
        if ($key !== null && isset($ids[$key])) {
            return $ids[$key];
        }

        $id = self::lookupCoordsId($goCoords);
        if ($key !== null && $id !== null) {
            $ids[$key] = $id;
            $readAtWrites = \App\Database\QueryCounter::writesTo('coords');
        }

        return $id;
    }

    private static function lookupCoordsId($goCoords){

        $db = new Db();

        // Validate input
        if (!isset($goCoords->x, $goCoords->y, $goCoords->z, $goCoords->plan)) {
            error_log("[View::get_coords_id] ERROR: Missing required coordinate fields");
            error_log("[View::get_coords_id] Coords object: " . print_r($goCoords, true));
            return null;
        }

        $sql = '
        SELECT id FROM coords WHERE x = ? AND y = ? AND z = ? AND plan = ?
        ';

        $res = $db->exe($sql, array($goCoords->x, $goCoords->y, $goCoords->z, $goCoords->plan));


        if(!$res->num_rows){

            $coordsData = [
                'x' => (int)$goCoords->x,
                'y' => (int)$goCoords->y,
                'z' => (int)$goCoords->z,
                'plan' => (string)$goCoords->plan
            ];

            try {
                /* Upsert idempotent, PAS insert + get_last_id : deux requêtes
                 * qui découvrent la même case au même instant doivent obtenir
                 * le MÊME id. ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)
                 * fait rendre à LAST_INSERT_ID() la ligne existante quand la
                 * clé unique (plan, z, x, y) casse l'insertion — la forme
                 * marche donc pour les deux chemins.
                 *
                 * get_last_id('coords') faisait « ORDER BY id DESC LIMIT 1 »,
                 * c'est-à-dire le MAX de TOUTE la table : sous concurrence il
                 * rendait la case d'un autre joueur. */
                $db->exe(
                    'INSERT INTO coords (x, y, z, plan) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
                    array($coordsData['x'], $coordsData['y'], $coordsData['z'], $coordsData['plan'])
                );

                $row = $db->exe('SELECT LAST_INSERT_ID() AS id')->fetch_assoc();
                $coordsId = (int) ($row['id'] ?? 0);

                /* Repli : en simulation les écritures sont avalées par
                 * SimulationGuard, donc LAST_INSERT_ID() ne désigne pas notre
                 * ligne. On relit alors par coordonnées plutôt que de rendre
                 * un id faux. */
                if (!$coordsId) {
                    $again = $db->exe($sql, array($goCoords->x, $goCoords->y, $goCoords->z, $goCoords->plan));
                    if (!$again->num_rows) {
                        return null;
                    }
                    $coordsId = (int) $again->fetch_object()->id;
                }
                /* Pas de log du chemin nominal : l'auto-création de coords
                 * est un événement normal et fréquent (exploration de la
                 * carte) — le journaliser noie les vraies erreurs, et
                 * PHPUnit 12 capture error_log() et marque risky tout test
                 * qui passe par ici. Les échecs restent logués ci-dessous. */
            } catch (\Exception $e) {
                error_log("[View::get_coords_id] ERROR creating coords: " . $e->getMessage());
                error_log("[View::get_coords_id] Coords data: " . print_r($coordsData, true));
                return null;
            }
        }

        else{

            $row = $res->fetch_object();

            $coordsId = $row->id;
        }

        return $coordsId;
    }


    public static function get_free_coords_id_arround(&$goCoords, $p=1, bool $avoidElements = false){


        /* Sous terre, une case sans sol creusé (map_tiles) est de la roche
         * pleine : on n'y débarque pas. Sans ce filtre, l'arrivée d'un
         * escalier tombait dans la roche et go.php démarrait `creuser`
         * depuis la surface — refusé, l'escalier ne menait jamais en bas.
         * Au-dessus du niveau 0, une case sans tuile est du vide : on n'y
         * débarque pas non plus (Element::hasFloor). */
        $dug = null;

        if((int) $goCoords->z !== 0){

            $dug = array();

            $res = (new Db())->exe(
                'SELECT c.x, c.y FROM map_tiles t INNER JOIN coords c ON c.id = t.coords_id WHERE c.z = ? AND c.plan = ?',
                array($goCoords->z, $goCoords->plan)
            );

            while($row = $res->fetch_object()){

                $dug[] = $row->x .','. $row->y;
            }
        }


        $coordsTaken = View::get_coords_taken($goCoords);

        if(\App\Module\Modules::on(\App\Module\Module::Materials, null, isset($goCoords->plan) ? (string) $goCoords->plan : null)){

            $res = (new Db())->exe(
                'SELECT c.x, c.y FROM map_materials m INNER JOIN coords c ON c.id = m.coords_id WHERE c.z = ? AND c.plan = ?',
                array($goCoords->z, $goCoords->plan)
            );

            while($row = $res->fetch_object()){

                $coordsTaken[] = $row->x .','. $row->y;
            }
        }

        /* A teleport does not drop anyone into water or lava; a push or a
         * projection may. */
        if($avoidElements){

            $res = (new Db())->exe(
                'SELECT c.x, c.y FROM map_elements e INNER JOIN coords c ON c.id = e.coords_id WHERE c.z = ? AND c.plan = ?',
                array($goCoords->z, $goCoords->plan)
            );

            while($row = $res->fetch_object()){

                $coordsTaken[] = $row->x .','. $row->y;
            }
        }

        $coordsArround = View::get_coords_arround($goCoords, $p);
        $coordsArround = array_diff($coordsArround, $coordsTaken);

        if($dug !== null){

            $coordsArround = array_intersect($coordsArround, $dug);
        }


        while(true){


            if(!count($coordsArround)){

                /* Hors du niveau 0 : pas de voisine libre au sol — la
                 * destination elle-même dès qu'elle a un sol (la case de
                 * l'escalier), plutôt que d'élargir et débarquer à
                 * plusieurs cases de là. */
                if($dug !== null && in_array($goCoords->x .','. $goCoords->y, $dug)){

                    break;
                }

                $p++;

                /* Rien de libre (et creusé, sous terre) à portée. */
                if($p > 10){

                    break;
                }

                $coordsArround = View::get_coords_arround($goCoords, $p);

                $coordsArround = array_diff($coordsArround, $coordsTaken);

                if($dug !== null){

                    $coordsArround = array_intersect($coordsArround, $dug);
                }

                continue;
            }


            shuffle($coordsArround);


            $randCoords = array_pop($coordsArround);

            $goCoords->x = explode(',', $randCoords)[0];
            $goCoords->y = explode(',', $randCoords)[1];


            break;
        }


        $coordsId = View::get_coords_id($goCoords);


        return $coordsId;
    }

    public static function get_coords_from_id($id){
        $sql = '
        SELECT
        x,y,z,plan
        FROM
        coords AS c
        WHERE 
        c.id = ?
        ';

        $db = new Db();

        $res = $db->exe($sql, $id);

        if(!$res->num_rows){

            exit('error coords');
        }


        $row = $res->fetch_object();


        $coords = (object) array(
            'x'=>$row->x,
            'y'=>$row->y,
            'z'=>$row->z,
            'plan'=>$row->plan
        );

        return $coords;
    }


    public static function get_coords($table, $id):object{

        $sql = '
        SELECT
        x,y,z,plan
        FROM
        coords AS c
        INNER JOIN
        map_'. $table .' AS w
        ON
        w.coords_id = c.id
        WHERE
        w.id = ?
        ';

        $db = new Db();

        $res = $db->exe($sql, $id);

        if(!$res->num_rows){

            exit('error coords');
        }


        $row = $res->fetch_object();


        $coords = (object) array(
            'x'=>$row->x,
            'y'=>$row->y,
            'z'=>$row->z,
            'plan'=>$row->plan
        );

        return $coords;
    }


    public static function get_distance($coords1, $coords2){

        $coords1 = (array) $coords1;

        $coords2 = (array) $coords2;


        // not same z error
        if($coords1['z'] != $coords2['z'])
            return 100000000;

        // not same plan error
        if($coords1['plan'] != $coords2['plan'])
            return 100000000;


        $difX = abs($coords1['x'] - $coords2['x']) ;
        $difY = abs($coords1['y'] - $coords2['y']) ;

        if( $difX > $difY ) return $difX ;
        else return $difY ;
    }

    /**
     * The entity cell nearest a point, or its declared point.
     *
     * That is what a shot aims at: aiming at a far cell traced a line through
     * the object's own body, and it screened the shot meant for it.
     *
     * @return object coords {x, y, z, plan}
     */
    public static function get_nearest_cell_of($coords, int $entityId, $fallbackCoords)
    {
        $coords = (array) $coords;
        $nearest = null;
        $best = null;

        foreach ((new \App\Service\Map\EntityCellService())->cellsOf($entityId) as $cell) {
            $candidate = (object) [
                'x' => (int) $cell['x'], 'y' => (int) $cell['y'],
                'z' => (int) $cell['z'], 'plan' => (string) $cell['plan'],
            ];

            $distance = self::get_distance($coords, $candidate);

            if ($best === null || $distance < $best) {
                $best = $distance;
                $nearest = $candidate;
            }
        }

        return $nearest ?? $fallbackCoords;
    }

    /**
     * Distance to an ENTITY, measured to its nearest cell.
     *
     * One is next to an object as soon as one is next to any of its cells;
     * `get_distance()` measures to a point, which a multi-cell object is not.
     *
     * With no cells at all, falls back to the declared point.
     */
    public static function get_distance_to_entity($coords, int $entityId, $fallbackCoords = null): int
    {
        $coords = (array) $coords;
        $nearest = null;

        foreach ((new \App\Service\Map\EntityCellService())->cellsOf($entityId) as $cell) {
            $distance = self::get_distance($coords, [
                'x' => (int) $cell['x'], 'y' => (int) $cell['y'],
                'z' => (int) $cell['z'], 'plan' => (string) $cell['plan'],
            ]);

            if ($nearest === null || $distance < $nearest) {
                $nearest = $distance;
            }
        }

        if ($nearest !== null) {
            return $nearest;
        }

        /* With no cells at all — an entity nothing has synchronised — measure
         * as before, to the point it declares. A correct set of cells always
         * holds one there, so the two agree once the table is up to date. */
        return $fallbackCoords === null ? 100000000 : self::get_distance($coords, $fallbackCoords);
    }


    /**
     * Avatar de repli d'une structure sans visuel : ses deux premières
     * lettres dans un cadre, en SVG inline (data-URI). Rester une URL
     * d'image garde tout l'aval intact — le damier émet le même
     * <image data-table="players"> (bouton Aller de js/view.js, ombre
     * .avatar-shadow), et la fiche peut l'afficher en grand.
     */
    /** Per-request memo of the type cut-outs, for the multi-cell sprites. */
    private static ?array $typeFootprints = null;

    /** @return array<string, \App\Service\Map\Footprint> */
    private static function typeFootprints(): array{

        return self::$typeFootprints ??= (new \App\Service\Map\EntityTypeFootprintService())->catalogue();
    }

    /**
     * The one rule for what a structure SHOWS: its type's avatar
     * (resolveAvatar's fallback chain), else the initials frame. The
     * board and the build picker's ghost read HERE — a second copy of
     * the chain would drift.
     */
    public static function structureSprite(string $type, string $name): string{

        $resolved = \App\Service\BuildingService::resolveAvatar($type);

        return $resolved !== '' ? $resolved : self::structureInitialsAvatar($name);
    }

    /**
     * The one rule for what a placed OBJECT shows in VIGNETTES
     * (inventory rows, previews, peeks): its item art
     * (img/items/{type}), else the structure chain — a chest without a
     * picture wears its initials frame like any structure.
     */
    public static function exemplarSprite(string $itemName, string $label): string{

        foreach(['webp', 'png'] as $ext){

            $img = 'img/items/'. $itemName .'.'. $ext;

            if(file_exists($img)){

                return $img;
            }
        }

        return self::structureSprite($itemName, $label);
    }

    /**
     * The same object on the BOARD: the structure art first — a placed
     * chest is scenery-scale, its walls sprite fills the tile where the
     * item icon is a small vignette — then the item art, then the
     * initials frame.
     */
    public static function boardExemplarSprite(string $itemName, string $label): string{

        $resolved = \App\Service\BuildingService::resolveAvatar($itemName);

        if($resolved !== ''){

            return $resolved;
        }

        foreach(['webp', 'png'] as $ext){

            $img = 'img/items/'. $itemName .'.'. $ext;

            if(file_exists($img)){

                return $img;
            }
        }

        return self::structureInitialsAvatar($label);
    }

    public static function structureInitialsAvatar(string $name): string{

        $name = trim($name);
        $initials = mb_strtoupper(mb_substr($name, 0, 1), 'UTF-8')
            . mb_strtolower(mb_substr($name, 1, 1), 'UTF-8');

        // width/height : les dimensions intrinsèques sont OBLIGATOIRES —
        // sans elles, un <img> dans un conteneur shrink-to-fit (fiche)
        // s'effondre à 0. Vectoriel : le damier le rend à 50px sans perte.
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="200" viewBox="0 0 50 50">'
            . '<rect x="2.5" y="2.5" width="45" height="45" rx="7" fill="#efe3c4" stroke="#5b4322" stroke-width="3"/>'
            . '<rect x="7" y="7" width="36" height="36" rx="4" fill="none" stroke="#b39767" stroke-width="1.5"/>'
            . '<text x="25" y="27" text-anchor="middle" dominant-baseline="central"'
            . ' font-family="Georgia,serif" font-size="19" font-weight="bold" fill="#4a3115">'
            . htmlspecialchars($initials, ENT_QUOTES, 'UTF-8')
            . '</text></svg>';

        return 'data:image/svg+xml;charset=utf-8,' . rawurlencode($svg);
    }


    /**
     * The cells this board shows, as MainView records them
     * (BoardChanges::drawn): the viewer's footprint grown by its Perception.
     *
     * @return array{plan: string, z: int, x_min: int, x_max: int, y_min: int, y_max: int}
     */
    public function area(): array
    {
        return array(
            'plan' => (string) $this->coords->plan,
            'z' => (int) $this->coords->z,
            'x_min' => (int) $this->coords->x - (int) $this->p,
            'x_max' => (int) $this->coords->x + (int) $this->p + $this->footW - 1,
            'y_min' => (int) $this->coords->y - (int) $this->p - ($this->footH - 1),
            'y_max' => (int) $this->coords->y + (int) $this->p,
        );
    }


    public static function delete_double($player){


        $url = 'img/foregrounds/doubles/'. $player->id .'.png';

        /* Le double est un SUIVANT, plus une ligne de décor : il se retire de
         * sa propre table. L'ancienne version supprimait au passage tout
         * `map_foregrounds` portant ce nom — sans filtre de joueur. */
        $name = 'doubles/'. $player->id;

        (new Db())->exe(
            'DELETE FROM players_followers WHERE player_id = ? AND name = ?',
            array($player->id, $name)
        );

        if (file_exists($url)) {
            unlink($url); // Delete the file
        }

        if(!isset($player->coords)){

            $player->getCoords();
        }

        \App\Service\Map\BoardChanges::cell($player->coords);
    }

    /**
     * La case est-elle vide ? — délègue à TileOccupancyService::isVacant(),
     * qui porte les trois questions d'occupation au même endroit (le pas,
     * l'atterrissage, la construction). Comportement inchangé.
     */
    public static function is_free($coords): bool {

        if((new \App\Service\Map\SolidGroundService())->isSolid($coords)){

            return false;
        }

        /* Lecture SEULE : surtout pas get_coords_id(), qui CRÉE la case
         * absente — un prédicat de lecture ne doit rien écrire. */
        $res = (new Db())->exe(
            'SELECT id FROM coords WHERE x = ? AND y = ? AND z = ? AND plan = ?',
            [$coords->x, $coords->y, $coords->z, $coords->plan]
        );

        // Case jamais créée : rien ne peut s'y trouver.
        if (!$res || !$res->num_rows) {
            return true;
        }

        $coordsId = $res->fetch_object()->id;

        return (new \App\Service\Map\TileOccupancyService())->isVacant((int) $coordsId);
    }
}
