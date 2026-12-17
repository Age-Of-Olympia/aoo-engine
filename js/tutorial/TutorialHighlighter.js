/**
 * TutorialHighlighter - Element highlighting for tutorial
 *
 * Features:
 * - Highlights target elements with overlay
 * - Pulsating animation for validation steps
 * - Z-index management
 * - Multiple element support
 */
class TutorialHighlighter {
    constructor() {
        this.highlights = [];
        this.positionManager = new TutorialPositionManager();
    }

    /**
     * Highlight element(s)
     *
     * @param {string} selector CSS selector
     * @param {object} options { pulsate: boolean, color: string }
     */
    highlight(selector, options = {}) {
        const $elements = $(selector);

        if ($elements.length === 0) {
            console.warn('[TutorialHighlighter] No elements found for selector:', selector);
            // Debug: Try to understand why
            console.warn('[TutorialHighlighter] DOM ready?', document.readyState);
            console.warn('[TutorialHighlighter] Trying alternate selectors...');
            console.warn('[TutorialHighlighter] .case elements:', $('.case').length);
            console.warn('[TutorialHighlighter] .case[data-coords] elements:', $('.case[data-coords]').length);
            console.warn('[TutorialHighlighter] image elements:', $('image').length);

            // Debug: Show actual data-coords values that exist
            const allCoords = [];
            $('.case[data-coords]').each((idx, el) => {
                const coords = $(el).attr('data-coords');
                if (idx < 10) { // Show first 10
                    allCoords.push(coords);
                }
            });
            console.warn('[TutorialHighlighter] Sample data-coords values:', allCoords);

            // Debug: Check if player avatar exists
            const $avatar = $('#current-player-avatar');
            if ($avatar.length > 0) {
                const avatarX = $avatar.attr('x');
                const avatarY = $avatar.attr('y');
                console.warn('[TutorialHighlighter] Player avatar found at x:', avatarX, 'y:', avatarY);

                // Try to find the case at player position
                const playerCase = $(`.case[x="${avatarX}"][y="${avatarY}"]`);
                console.warn('[TutorialHighlighter] Case at player position:', playerCase.length, playerCase.attr('data-coords'));
            }

            if (!this.highlights.length) {
                this.hideSpotlightOverlay();
            }
            return;
        }


        // Log element details for debugging
        $elements.each((idx, el) => {
            const rect = el.getBoundingClientRect();
        });

        // Padding (px) extends both the gold-bordered highlight box AND
        // the SVG mask cut-out outward from the element. Used to cover
        // not just the element but the surrounding zone the player needs
        // to interact with — e.g. highlight the player avatar with a
        // 50 padding to reveal the 8 walkable tiles around them. On the
        // board it counts in board units, 50 a tile (see paddingOf).
        const padding = Number.isFinite(options.padding) ? options.padding : 0;

        // Silent highlights contribute only to the spotlight cut-out
        // (un-dim the area) — no gold border, no glow. Used for
        // additional context the player needs to see without crowding
        // the visual hierarchy. The main target keeps the yellow box.
        const silent = options.silent === true;

        $elements.each((index, element) => {
            const $element = $(element);


            // Create highlight box (skipped in silent mode — the spotlight
            // cut-out is the only visible cue then).
            const $highlight = silent ? $() : $('<div class="tutorial-highlight"></div>');

            if (!silent) {
                // Add pulsate class if needed
                if (options.pulsate) {
                    $highlight.addClass('pulsate');
                }

                // Custom color
                if (options.color) {
                    $highlight.css('border-color', options.color);
                }

                // Position highlight box
                this.positionHighlight($highlight, $element, padding);
            }

            // Add to DOM (no-op for silent — $highlight is empty jQuery).
            if (!silent) {
                $('body').append($highlight);
            }

            // Generate unique ID for tracking
            const trackingId = `highlight_${Date.now()}_${index}`;

            // Track for cleanup. padding is needed for the SVG mask
            // cut-out so it stays in sync with the visible box.
            const item = {
                $highlight: $highlight,
                $element: $element,
                selector: selector,
                index: index,
                trackingId: trackingId,
                padding: padding
            };
            this.highlights.push(item);

            if (!silent) {
                // Use shared position manager for automatic repositioning
                this.positionManager.track(trackingId, $highlight, ($hl) => {
                    this.positionHighlight($hl, this.target(item), padding);
                });

                // Watch for DOM changes on the element itself (e.g., when button expands)
                const elementObserver = new MutationObserver(() => {
                    this.positionHighlight($highlight, this.target(item), padding);
                });

                elementObserver.observe(element, {
                    attributes: true,    // Watch for attribute changes (class, style)
                    childList: true,     // Watch for child elements being added/removed
                    subtree: true,       // Watch descendants too
                    characterData: true  // Watch for text changes
                });

                // Store observer for cleanup
                item.elementObserver = elementObserver;
            }

            // Fade in
            $highlight.fadeIn(200, () => {
            });
        });

        // Show the spotlight overlay (single dark layer for all highlights)
        this.showSpotlightOverlay();
    }

    /**
     * Position highlight box around element
     */
    positionHighlight($highlight, $element, padding = 0) {
        // Compute the union in VIEWPORT coords so the parent rect and
        // child rects (both via getBoundingClientRect) are in the same
        // space. Scroll offset is added once, at the end, when writing
        // the CSS top/left. The previous version mixed scroll-adjusted
        // parent coords (TutorialPositionManager.getElementPosition)
        // with raw child rects → on any scrolled page, the union check
        // `r.bottom > maxY` always failed and the highlight box stayed
        // clipped to the parent's max-height. Bit step 18 (use_fouiller)
        // when the user had scrolled down to the action panel.
        const r = $element[0].getBoundingClientRect();
        if (r.width === 0 || r.height === 0) {
            console.warn('[TutorialHighlighter] ⚠️ Element has zero dimensions!', {
                width: r.width,
                height: r.height,
                element: $element[0]
            });
        }

        const pos = { top: r.top, left: r.left, width: r.width, height: r.height };
        const bounds = TutorialHighlighter.unionWithVisibleChildren($element[0], pos);

        const scrollTop = window.pageYOffset || document.documentElement.scrollTop;
        const scrollLeft = window.pageXOffset || document.documentElement.scrollLeft;

        // 5px breathing room for the gold border + caller-supplied
        // padding to extend the highlight outward (e.g. cover the 8
        // tiles around the player avatar).
        const gap = 5 + this.paddingOf($element, padding);
        $highlight.css({
            top: `${bounds.top + scrollTop - gap}px`,
            left: `${bounds.left + scrollLeft - gap}px`,
            width: `${bounds.width + gap * 2}px`,
            height: `${bounds.height + gap * 2}px`
        });

    }

    /**
     * Return a rect that contains `pos` plus any direct children of
     * `el` whose own getBoundingClientRect spills BELOW or to the
     * RIGHT of `pos`. Children that extend above/left of `pos` are
     * ignored — that direction was never the use case (max-height
     * clipping always overflows downward) and including it picked up
     * stray artifacts from inline children / <br> rects (action panel
     * highlight reported a tall box extending above the visible
     * buttons).
     *
     * Static so the spotlight code can reuse it without instantiating.
     */
    static unionWithVisibleChildren(el, pos) {
        if (!el || !el.children || el.children.length === 0) {
            return pos;
        }

        let maxX = pos.left + pos.width;
        let maxY = pos.top + pos.height;

        for (const child of el.children) {
            const r = child.getBoundingClientRect();
            if (r.width === 0 && r.height === 0) {
                continue;
            }
            if (r.right > maxX) maxX = r.right;
            if (r.bottom > maxY) maxY = r.bottom;
        }

        return {
            top: pos.top,
            left: pos.left,
            width: maxX - pos.left,
            height: maxY - pos.top
        };
    }

    /**
     * Clear all highlights
     *
     * @param {boolean} keepDim - Leave the dim layer up for the next highlight
     * @returns {Promise} Resolves when all highlights are removed
     */
    clearAll(keepDim = false) {
        const fadePromises = [];

        this.highlights.forEach(item => {
            // Create promise for fadeOut animation
            const fadePromise = new Promise(resolve => {
                item.$highlight.fadeOut(200, () => {
                    item.$highlight.remove();
                    resolve();
                });
            });
            fadePromises.push(fadePromise);

            // Untrack from position manager
            if (item.trackingId) {
                this.positionManager.untrack(item.trackingId);
            }

            // Disconnect element observer if exists
            if (item.elementObserver) {
                item.elementObserver.disconnect();
            }
        });

        this.highlights = [];

        if (!keepDim) {
            this.hideSpotlightOverlay();
        }


        // Return promise that resolves when all fadeOuts complete
        return Promise.all(fadePromises);
    }

    /**
     * Clear specific highlight
     */
    clear(selector) {
        this.highlights = this.highlights.filter(item => {
            if (item.$element.is(selector)) {
                item.$highlight.fadeOut(200, () => item.$highlight.remove());
                return false;
            }
            return true;
        });
    }

    /**
     * The element a highlight points at. The board, the pills and the card
     * are redrawn in place: an element that left the page is looked up
     * again by its selector.
     */
    target(item) {
        if (!item.$element[0].isConnected) {
            const $fresh = $(item.selector).eq(item.index);
            if ($fresh.length) {
                item.$element = $fresh;
            }
        }
        return item.$element;
    }

    /** Screen pixels of a padding: on the board it follows the tiles' size. */
    paddingOf($element, padding) {
        const svg = $element[0].closest('#svg-view');
        return svg ? padding * svg.getBoundingClientRect().width / svg.viewBox.baseVal.width : padding;
    }

    /** Put boxes and cut-outs back on their targets. */
    updatePositions() {
        this.highlights.forEach(item => {
            if (item.$highlight.length) {
                this.positionHighlight(item.$highlight, this.target(item), item.padding);
            }
        });
        if ($('#tutorial-spotlight-overlay').length) {
            this.refreshSpotlight();
        }
    }

    /**
     * Show the spotlight overlay.
     *
     * Renders a fullscreen dim with one cut-out per "thing the player
     * needs to see" — each highlighted target plus the open #ui-card
     * — using an SVG mask. Each cut-out matches the actual element
     * rectangle, so unrelated chrome stays dimmed without forcing a
     * giant union bounding box (the previous bounding-box approach
     * lit up huge empty regions between the map and the card).
     *
     * Falls back to a plain fullscreen dim when no element is on
     * screen (info / dialog steps off the map page).
     */
    showSpotlightOverlay() {
        $('#tutorial-spotlight-overlay').remove();

        const holes = this.computeSpotlightHoles();
        const $overlay = $(this.buildSpotlightSvg(holes));
        // Show immediately so the handoff from #tutorial-pre-dim
        // (server-rendered placeholder) doesn't flash un-dimmed
        // content on reload.
        $overlay.css('display', 'block');
        $('body').append($overlay);

        // Now that the SVG spotlight is in place, retire the pre-dim
        // placeholder. TutorialUI defers the drop for semi-blocking
        // + highlight steps so the page stays continuously dim
        // through ensurePanelVisibility, show_delay, and tooltip
        // setup; this is the handoff point.
        $('#tutorial-pre-dim').remove();

        // Hide the regular tutorial overlay to avoid double darkening
        $('#tutorial-overlay').addClass('has-spotlight');

        // Re-render on viewport changes so the holes track the elements.
        this.bindSpotlightReposition();

        // Mark non-walkable tiles inside any padded highlight zone
        // with an X so the player can tell at a glance which tiles
        // they cannot walk on (walls, occupied cells).
        this.refreshBlockedTileMarkers();
    }

    /**
     * Screen rects of every padded highlight (e.g. the one-tile ring
     * around the player on a movement step), padding included.
     */
    paddedZones() {
        const zones = [];
        this.highlights.forEach(item => {
            if (!item.padding || item.padding <= 0) {
                return;
            }
            const $el = this.target(item);
            const r = $el[0].getBoundingClientRect();
            if (r.width === 0 || r.height === 0) {
                return;
            }
            const padding = this.paddingOf($el, item.padding);
            zones.push({
                left: r.left - padding,
                top: r.top - padding,
                right: r.right + padding,
                bottom: r.bottom + padding
            });
        });
        return zones;
    }

    /**
     * Drop a red × on every .case inside a padded highlight zone that
     * is NOT walkable (no .go class) and is NOT the player's own tile.
     * Visual cue for the user: "you can walk in this lit area, but not
     * on tiles marked with ×".
     *
     * Idempotent — clears previous markers first.
     */
    refreshBlockedTileMarkers() {
        // Per-tile placement is delegated to the shared helper in
        // blocked-tiles.js (also used by the regular-game display
        // option `showBlockedTiles`). No padded highlight → no markers.
        const zones = this.paddedZones();

        if (typeof window.drawBlockedTileMarkers !== 'function') {
            return;
        }
        if (zones.length === 0) {
            window.clearBlockedTileMarkers('blocked-tile-marker');
            return;
        }
        // Inside the board, which clips them and stays under the panels
        window.drawBlockedTileMarkers(zones, 'blocked-tile-marker', $('#svg-container'));
    }

    /**
     * Build the SVG markup for the spotlight overlay.
     *
     * @param {Array<{top:number,left:number,width:number,height:number}>} holes
     * @returns {string}
     */
    buildSpotlightSvg(holes) {
        const w = window.innerWidth;
        const h = window.innerHeight;
        const padding = 4; /* breathing room around each cut-out */
        const radius = 6;  /* rounded corners on cut-outs */

        const holeMarkup = holes.map(r => {
            const x = Math.round(r.left - padding);
            const y = Math.round(r.top - padding);
            const rw = Math.round(r.width + padding * 2);
            const rh = Math.round(r.height + padding * 2);
            return `<rect x="${x}" y="${y}" width="${rw}" height="${rh}" rx="${radius}" ry="${radius}" fill="black"/>`;
        }).join('');

        // Display size matches viewBox in CSS pixels (not 100vw/100vh). On
        // mobile, `100vh` often tracks the layout viewport (URL-bar-collapsed
        // height) while `window.innerWidth/Height` track the visual viewport;
        // the mismatch would stretch the viewBox content via
        // preserveAspectRatio="none" and shift cut-outs away from their
        // targets, even though getBoundingClientRect (used for both the holes
        // and the gold-bordered .tutorial-highlight) stays accurate. The
        // bordered box uses no SVG and is unaffected — only the spotlight
        // drifted.
        return `
            <svg id="tutorial-spotlight-overlay"
                 width="${w}" height="${h}"
                 viewBox="0 0 ${w} ${h}"
                 preserveAspectRatio="none"
                 style="display:none; position:fixed; top:0; left:0; width:${w}px; height:${h}px; z-index:9998; pointer-events:none;">
                <defs>
                    <mask id="tutorial-spotlight-mask" maskUnits="userSpaceOnUse">
                        <rect width="${w}" height="${h}" fill="white"/>
                        ${holeMarkup}
                    </mask>
                </defs>
                <rect width="${w}" height="${h}"
                      fill="black" fill-opacity="0.5"
                      mask="url(#tutorial-spotlight-mask)"/>
            </svg>`;
    }

    /**
     * The set of screen-space rects to cut out of the dim:
     *   - every currently-tracked highlight target
     *   - the open #ui-card (read its text, click its action buttons)
     *
     * Caller treats an empty list as "fullscreen dim" — useful for
     * info steps that have no on-screen target.
     */
    computeSpotlightHoles() {
        const rects = [];

        const push = ($el, pad = 0) => {
            if (!$el || !$el.length) {
                return;
            }
            const el = $el[0];
            let r = el.getBoundingClientRect();
            if (r.width === 0 || r.height === 0) {
                return;
            }
            // Some targets clip their own bounding rect via max-height
            // (e.g. .card-actions: max-height 100px) even though child
            // buttons render below. Expand to include those children so
            // the spotlight cut-out matches what the player actually
            // sees and can click.
            r = TutorialHighlighter.unionWithVisibleChildren(el, {
                top: r.top, left: r.left, width: r.width, height: r.height
            });
            rects.push({
                top: r.top - pad,
                left: r.left - pad,
                width: r.width + pad * 2,
                height: r.height + pad * 2
            });
        };

        // Each highlight may carry a padding so the cut-out stays in
        // sync with the visible gold-bordered box.
        this.highlights.forEach(item => push(this.target(item), this.paddingOf(item.$element, item.padding)));

        // The character card. Its action buttons sit in .card-actions
        // which is position:absolute (out of normal flow), so #ui-card's
        // own bounding rect cuts off any actions past the first ~3.
        // Push both rects so every action button stays un-dimmed.
        push($('#ui-card:visible'));
        push($('#ui-card:visible .card-actions'));

        return rects;
    }

    /**
     * Re-render the spotlight on resize / scroll so the holes follow
     * their elements. Idempotent — only binds once per highlighter
     * instance.
     */
    bindSpotlightReposition() {
        if (this.spotlightRepositionBound) {
            return;
        }
        this.spotlightRepositionBound = true;

        const reposition = () => {
            if (!$('#tutorial-spotlight-overlay').length) {
                return; /* nothing to redraw */
            }
            /* After the HUD has laid the board out again */
            requestAnimationFrame(() => this.updatePositions());
        };

        window.addEventListener('resize', reposition);
        window.addEventListener('scroll', reposition, true);
    }

    /**
     * Rebuild the spotlight markup in place (preserves visibility,
     * skips fade-in) so resize/scroll updates feel instant.
     */
    refreshSpotlight() {
        const wasVisible = $('#tutorial-spotlight-overlay').is(':visible');
        $('#tutorial-spotlight-overlay').remove();

        const holes = this.computeSpotlightHoles();
        const $overlay = $(this.buildSpotlightSvg(holes));
        if (wasVisible) {
            $overlay.css('display', 'block');
        }
        $('body').append($overlay);

        // Re-place the blocked-tile markers so they track resize/scroll.
        this.refreshBlockedTileMarkers();
    }

    /**
     * Hide the spotlight overlay
     */
    hideSpotlightOverlay() {
        $('#tutorial-spotlight-overlay').fadeOut(200, () => {
            $('#tutorial-spotlight-overlay').remove();
        });
        $('.blocked-tile-marker').remove();

        // Restore regular tutorial overlay
        $('#tutorial-overlay').removeClass('has-spotlight');
    }
}

// Export for global use
window.TutorialHighlighter = TutorialHighlighter;
