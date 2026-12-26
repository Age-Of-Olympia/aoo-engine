<?php
namespace App\View;

use Classes\Player;
use App\Service\ActionService;
use App\Service\DivineChantService;
use App\Service\Action\IconCatalog;
use App\View\Action\ActionIconView;

final class PantheonView
{
    /** @param array<int,array<string,mixed>> $cards
     * @param array<string,int> $v */
    public static function render(Player $player,array $cards,array $v,string $token): void
    {
        $esc=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES);
        $divine=isset($cards[$player->id]);
        $actions = new ActionService();
        $costs = $actions->getCostsArray('consacrer', null, $player);
        $icons = new ActionIconView();
        $prayer = $actions->getActionByName('prier');
        $prayIcon = $prayer ? $icons->forActionBar($prayer) : $icons->render('ra-crowned-heart');
        $book = 'gi-delapouite-secret-book';
        $choir = 'gi-lorc-resonance';
        ?>
        <link rel="stylesheet" href="css/pantheon.css?v=8">
        <style><?= (new IconCatalog())->cssFor([$book, $choir]) ?></style>
        <main id="pantheon" data-token="<?= $esc($token) ?>" data-player="<?= $player->id ?>">
            <nav><a href="index.php">← Retour au jeu</a> · <a href="classements.php?foi">Classement de la Foi</a></nav>
            <h1>Panthéon</h1>
            <p class="reserve">Points de foi : <b><?= (int)$player->data->pf ?> PF</b></p>
            <div id="faith-result" role="status"></div>
            <?php if (!$cards): ?>
                <p>Approchez-vous d’un Temenos et utilisez <strong>Vénérer</strong> pour découvrir votre première divinité.</p>
            <?php else: ?>
            <section class="pantheon-grid">
            <?php foreach ($cards as $god=>$row):
                $score=(int)$row['affinity'];
                $sign = match ($score <=> 0) {
                    1 => 'positive',
                    -1 => 'negative',
                    default => 'neutral',
                };
                $percent=min(100,abs($score/($score<0?$v['floor']:$v['cap']))*100);
                $fav=(bool)$row['favorite'];
                $name=$esc($row['name']);
                ?>
                <article data-god="<?= (int)$god ?>">
                    <header><?= $name ?>
                        <button class="star" aria-label="Choisir <?= $name ?> comme favori" aria-pressed="<?= $fav?'true':'false' ?>" <?= $divine?'disabled':'' ?>><?= $fav?'★':'☆' ?></button>
                    </header>
                    <div class="portrait <?= $sign ?>">
                        <img src="<?= $esc($row['portrait']) ?>" alt="">
                        <i style="height:<?= $percent ?>%"></i>
                        <b><span class="affinity-label">Affinité </span><?= $score > 0 ? '+'.$score : $score ?></b>
                    </div>
                    <div class="pantheon-actions">
                        <button class="pray" type="button" aria-label="Prier <?= $name ?>" data-label="Prier">
                            <?= $prayIcon ?>
                        </button>
                        <button class="revelations-open" type="button" aria-haspopup="dialog"
                                aria-label="Révélations de <?= $name ?>" data-label="Révélations">
                            <?= $icons->render($book) ?>
                        </button>
                        <?php if ($score >= $v['chant']): ?>
                            <button class="chant-open" type="button" aria-haspopup="dialog" data-chant="<?= (int)$god ?>"
                                    aria-label="Chant divin de <?= $name ?>" data-label="Chant divin">
                                <?= $icons->render(DivineChantService::ICON) ?>
                            </button>
                        <?php endif ?>
                        <?php if ($score >= $v['choir']): ?>
                            <button class="choir-open" type="button" aria-haspopup="dialog"
                                    aria-label="Chœur de <?= $name ?>" data-label="Chœur">
                                <?= $icons->render($choir) ?>
                            </button>
                        <?php endif ?>
                    </div>
                </article>
            <?php endforeach ?>
            </section>
            <?php endif ?>
            <details open>
                <summary>Règles d’affinité</summary>
                <?php if ($divine): ?>
                    <p>Votre affinité avec votre propre culte reste fixée à +1 000. Vous ne pouvez pas découvrir d’autres divinités.</p>
                <?php else: ?>
                    <p>Chaque divinité a son propre score d’affinité, compris entre <?= $v['floor'] ?> et <?= $v['cap'] ?>. Le signe + indique un gain de points et le signe − une perte.</p>
                    <ul>
                        <li><strong>Découverte</strong> · <?= sprintf('%+d',$v['discovery']) ?> points avec la divinité lors de votre première vénération à son Temenos.</li>
                        <li><strong>Prière</strong> · <?= sprintf('%+d',$v['prayer']) ?> points avec la divinité priée et <?= sprintf('%+d',$v['others']) ?> point<?= abs($v['others'])>1?'s':'' ?> avec chacune des autres divinités connues. Chaque prière rapporte aussi 1 à 3 PF.</li>
                        <li><strong>Chant lancé</strong> · <?= sprintf('%+d',$v['chant_gain']) ?> points avec la divinité chantée et <?= sprintf('%+d',$v['chant_others']) ?> points avec chacune des autres divinités connues. Le chanteur ne cumule pas ce gain avec celui du chant reçu.</li>
                        <li><strong>Chant reçu</strong> · <?= sprintf('%+d',$v['chant_received']) ?> point<?= abs($v['chant_received'])>1?'s':'' ?> avec la divinité chantée par un autre personnage, sans perte avec les autres divinités. Ce gain vaut aussi pour un chant maléfique ou d’intensité nulle. Si la divinité est inconnue, le gain est conservé jusqu’à sa découverte.</li>
                        <li><strong>Consécration</strong> · <?= sprintf('%+d',$v['consecration']) ?> points avec votre divinité favorite si l’Altar lui permet de conquérir un plan libre ou de contester un plan contrôlé par une autre divinité. Aucun gain si elle contrôle déjà le plan ou si le plan est déjà contesté.</li>
                        <li><strong>Destruction</strong> · <?= sprintf('%+d',$v['destruction']) ?> points avec la divinité dont vous détruisez un Altar consacré. Si vous ne la connaissez pas encore, cette variation s’applique à sa découverte.</li>
                    </ul>
                <?php endif ?>
                <p><strong>Révélations</strong> · Votre meilleure affinité avec chaque divinité débloque des anecdotes. Vous pouvez les relire gratuitement, même si votre affinité diminue.</p>
                <p>Les droits suivants s’ouvrent dès que vous atteignez le seuil d’affinité avec la divinité concernée. L’affinité ne se dépense pas.</p>
                <ul>
                    <li><strong><?= $v['altar'] ? $v['altar'].' points' : 'Affinité nulle ou positive' ?></strong> pour consacrer un Altar neutre à votre divinité favorite<?php if ($costs): ?>. L’action coûte <?= $esc(implode(' et ',$costs)) ?><?php endif ?>.</li>
                    <li><strong><?= $v['chant'] ?> points</strong> pour entonner le chant divin de ce Dieu. Le chant coûte 4 Mvt, toutes vos actions restantes (au moins 1 A) et 10 PF par action. Il remplace tout chant déjà actif.</li>
                    <li><strong>Instruments</strong> · Un seul instrument équipé et en bon état modifie votre chant. Ses bonus figurent parmi les caractéristiques de l’objet dans votre inventaire. « Circulaire +1 » étend la zone à 5 × 5 cases, coins compris.</li>
                    <li><strong><?= $v['reward'] ?> points</strong> pour participer à la distribution mensuelle des récompenses si ce culte remporte la victoire.</li>
                    <li><strong><?= $v['choir'] ?> points</strong> pour lire et écrire dans son Chœur. Vous ne voyez que les messages envoyés pendant vos périodes d’accès et datant de moins de <?= $v['days'] ?> jour<?= $v['days']>1?'s':'' ?>.</li>
                </ul>
            </details>
            <dialog id="revelations" aria-labelledby="revelations-title">
                <div class="revelations-heading">
                    <h2 id="revelations-title"></h2>
                    <form method="dialog"><button>Fermer</button></form>
                </div>
                <div class="revelations-list" aria-live="polite"></div>
            </dialog>
            <dialog id="revelation-zoom" aria-label="Illustration agrandie">
                <form method="dialog"><button>Fermer</button></form>
                <img alt="">
            </dialog>
            <dialog id="choir"><button id="leave-choir" type="button">Fermer</button><h2></h2>
                <p>Les échos du Choeur de <span id="choir-deity"></span> résonnent en vous. Vous pouvez discuter avec les autres fervents adeptes.</p>
                <section aria-live="polite"></section>
                <form><textarea maxlength="1500" required aria-label="Message"></textarea><button>Envoyer</button></form>
                <output></output>
            </dialog>
        </main>
        <link rel="stylesheet" href="css/chant.css?v=4">
        <script src="js/chant.js?v=<?= filemtime(dirname(__DIR__, 2) . '/js/chant.js') ?>"></script>
        <script src="js/pantheon.js?v=7"></script>
        <?php
    }
}
