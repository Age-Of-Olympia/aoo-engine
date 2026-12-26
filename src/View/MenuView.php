<?php

namespace App\View;

use Classes\Str;
use Classes\Db;
use App\Factory\PlayerFactory;
use App\Tutorial\TutorialFeatureFlag;
use App\Tutorial\TutorialSessionManager;
use App\View\CaracsPanelRenderer;

class MenuView
{
    public static function renderMenu(): void
    {
        if (!empty($_SESSION['playerId'])) {
            ob_start();

            // Menu buttons
            echo '<a href="index.php" id="show-damier" title="Vue"><button>&nbsp;<span class="ra ra-chessboard"></span>&nbsp;</button></a><a href="#" id="show-caracs" title="Caractéristiques"><button><span class="ra ra-player"></span>&nbsp;Caractéristiques</button></a><a href="inventory.php" id="show-inventory" title="Inventaire"><button><span class="ra ra-ammo-bag"></span> Inventaire</button></a><!--a href="upgrades.php"><button><span class="ra ra-podium"></span> Améliorations</button></a--><a href="logs.php?light"><button><span class="ra ra-book"></span> Evènements</button></a><a href="map.php" title="Carte"><button>&nbsp;<span class="ra ra-scroll-unfurled"></span>&nbsp;</button></a><a href="forum.php?forum=Missives" title="Missives"><button id="missive-btn">&nbsp;<span class="ra ra-quill-ink"></span>&nbsp;</button></a><a href="pantheon.php"><button><span class="ra ra-candle"></span> Panthéon</button></a><a href="account.php" title="Profil"><button>&nbsp;<span class="ra ra-wrench"></span>&nbsp;</button></a>';

            // Add tutorial button (feature-flagged)
            // Only show if enabled for player AND they haven't completed it yet
            if (TutorialFeatureFlag::isEnabledForPlayer($_SESSION['playerId'])) {
                $db = new Db();
                $sessionManager = new TutorialSessionManager($db);
                $hasCompleted = $sessionManager->hasCompletedBefore($_SESSION['playerId']);

                if (!$hasCompleted) {
                    echo '<a href="#" id="tutorial-start-btn" title="Tutoriel"><button class="tx-btn-green"><span class="ra ra-compass"></span>&nbsp;Tutoriel</button></a>';
                }
            }

            // Inline the caracs panel when the user had it open before
            // the last navigation (cookie set by view.js on click). This
            // avoids the AJAX-driven layout shift on page reload.
            $caracsOpen = isset($_COOKIE['caracs_panel_open']) && $_COOKIE['caracs_panel_open'] === '1';
            if ($caracsOpen) {
                echo '<div id="load-caracs" style="display:block;">';
                echo CaracsPanelRenderer::render(PlayerFactory::active());
                echo '</div>';
            } else {
                echo '<div id="load-caracs"></div>';
            }

            // Output minified HTML
            echo Str::minify(ob_get_clean());

            /* Menu event handlers (not minified) */
            echo '<script>
                $(document).ready(function() {
                    /* Character panel toggle handler */
                    $("#show-caracs").click(function(e) {
                        e.preventDefault();
                        if ($("#load-caracs").is(":hidden")) {
                            $.ajax({
                                type: "POST",
                                url: "load_caracs.php",
                                success: function(data) {
                                    $("#load-caracs").html(data).fadeIn();
                                }
                            });
                        } else {
                            $("#load-caracs").hide();
                        }
                    });

                    /* After a first completion (flag set by js/tutorial/TutorialUI.js):
                     * fresh caracs, then the characteristics screen — the
                     * rewards are PI to spend. */
                    if (sessionStorage.getItem("tutorial_just_completed") === "true" &&
                        sessionStorage.getItem("tutorial_active") !== "true") {
                        sessionStorage.removeItem("tutorial_just_completed");

                        $.post("/api/player/refresh_caracs.php").always(function() {
                            if ($("#hud").length) {
                                /* HUD: the Caractéristiques panel (js/hud.js) */
                                $("#show-caracs").trigger("click");
                                return;
                            }
                            $.post("load_caracs.php", function(data) {
                                $("#load-caracs").html(data).fadeIn();
                            });
                        });
                    }

                    $(".menu-link").click(function(e) {
                        e.preventDefault();
                        let url = $(this).attr("href");
                        $.ajax({
                            type: "POST",
                            url: url,
                            success: function(data) {
                                $("#ajax-data").html(data);
                            }
                        });
                    });
                });
            </script>';

            // Tutorial button handler (feature-flagged, not minified)
            // Show if enabled for player (for replay option or new players)
            if (TutorialFeatureFlag::isEnabledForPlayer($_SESSION['playerId'])) {
                $db = new Db();
                $sessionManager = new TutorialSessionManager($db);
                $hasCompleted = $sessionManager->hasCompletedBefore($_SESSION['playerId']);

                // Only render JavaScript if button is visible OR if auto-start is triggered
                $shouldRenderJS = !$hasCompleted || (isset($_SESSION['auto_start_tutorial']) && $_SESSION['auto_start_tutorial']);

                if ($shouldRenderJS) {
                    echo '<!-- TUTORIAL_JS_START -->
                    <script>
                    console.log("[Menu] ===== TUTORIAL JAVASCRIPT BLOCK LOADED =====");
                    $(document).ready(function() {
                        console.log("[Menu] Setting up tutorial button handler");
                        console.log("[Menu] Button exists:", $("#tutorial-start-btn").length);

                        /* Tutorial start function (shared between button and auto-trigger) */
                        function startTutorialFlow() {
                            console.log("[Menu] Starting tutorial flow");

                            if (typeof window.initTutorial === "function" && !window.tutorialUI) {
                                console.log("[Menu] Initializing tutorial system");
                                window.initTutorial();
                            }

                            /* check_only: probing must not switch the session to the
                             * tutorial character, or the resume below skips the reload
                             * that draws the tutorial board. */
                            $.ajax({
                                url: "/api/tutorial/resume.php?check_only=1",
                                method: "GET",
                                dataType: "json",
                                success: function(response) {
                                    console.log("[Menu] Resume API response:", response);

                                    if (response.success && response.has_active_tutorial) {
                                        console.log("[Menu] Resuming active tutorial");
                                        if (typeof window.resumeTutorial === "function") {
                                            window.resumeTutorial();
                                        }
                                    } else {
                                        console.log("[Menu] Starting new tutorial");
                                        if (typeof window.startTutorial === "function") {
                                            window.startTutorial("first_time");
                                        }
                                    }
                                },
                                error: function(xhr, status, error) {
                                    console.error("[Menu] Resume API error:", status, error, xhr.responseText);

                                    if (typeof window.startTutorial === "function") {
                                        window.startTutorial("first_time");
                                    } else {
                                        aooAlert("Erreur: Le système de tutoriel n\'est pas chargé. Rechargez la page.");
                                    }
                                }
                            });
                        }

                        /* Button click handler (only if button exists) */
                        $("#tutorial-start-btn").click(function(e) {
                            e.preventDefault();
                            console.log("[Menu] Tutorial button clicked");
                            startTutorialFlow();
                        });
                        ' . (isset($_SESSION['auto_start_tutorial']) && $_SESSION['auto_start_tutorial'] ? '
                        /* Auto-trigger for new players */
                        console.log("[Menu] Auto-starting tutorial for new player");

                        /* Wait for tutorial scripts to be loaded before starting */
                        var tutorialLoadCheckInterval = setInterval(function() {
                            /* Check if tutorial initialization function exists */
                            if (typeof window.initTutorial === "function") {
                                console.log("[Menu] Tutorial scripts loaded, starting...");
                                clearInterval(tutorialLoadCheckInterval);
                                setTimeout(function() {
                                    startTutorialFlow();
                                }, 500); /* Small delay after scripts load */
                            } else {
                                console.log("[Menu] Waiting for tutorial scripts to load...");
                            }
                        }, 200); /* Check every 200ms */

                        /* Fallback timeout in case scripts never load */
                        setTimeout(function() {
                            clearInterval(tutorialLoadCheckInterval);
                            if (typeof window.initTutorial !== "function") {
                                console.error("[Menu] Tutorial scripts failed to load after 10s");
                                aooAlert("Erreur: Le système de tutoriel n\'a pas pu se charger. Rechargez la page.");
                                /* Remove loading overlay if it exists */
                                $("#tutorial-loading-overlay").remove();
                            }
                        }, 10000); /* 10 second timeout */
                        ' : '') . '
                    });
                </script>';
                }
            }
        }
    }
}
