/**
 * TutorialTooltip - Smart tooltip system for tutorial
 *
 * Features:
 * - Smart positioning (doesn't go off-screen)
 * - Multiple position options (top, bottom, left, right, center)
 * - Error message support
 * - Auto-dismiss for errors
 */
class TutorialTooltip {
    constructor() {
        this.$tooltip = null;
        this.errorTimeout = null;
        this.currentTargetSelector = null;
        this.currentPosition = 'center';
        this.positionManager = new TutorialPositionManager();
        this.trackingId = null;

        // Drag state
        this.isDragging = false;
        this.dragStartX = 0;
        this.dragStartY = 0;
        this.draggedPosition = null; // Store custom position after drag
    }

    /**
     * Show tooltip
     *
     * @param {string} title Tooltip title
     * @param {string} text Tooltip content (HTML allowed)
     * @param {string|null} targetSelector Element to point to
     * @param {string} position Position (top, bottom, left, right, center, center-top, center-bottom)
     * @param {boolean} requiresValidation If true, hide "Suivant" button (user must interact with game)
     */
    async show(title, text, targetSelector = null, position = 'center', requiresValidation = false) {
        // Update existing tooltip if present, otherwise create new
        if (this.$tooltip && this.$tooltip.length > 0) {
            // Define the update function
            const updateTooltip = async () => {
                // Update content while hidden
                this.$tooltip.find('.tooltip-title').text(title);
                this.$tooltip.find('.tooltip-text').html(text);
                this.$tooltip.removeClass('top bottom left right center center-top center-bottom').addClass(position);

                // Handle arrow - add if needed for directional positions, remove for centered
                const needsArrow = position !== 'center' && position !== 'center-top' && position !== 'center-bottom';
                const $existingArrow = this.$tooltip.find('.tooltip-arrow');

                if (needsArrow && $existingArrow.length === 0) {
                    // Need arrow but don't have one - add it
                    this.$tooltip.prepend('<div class="tooltip-arrow"></div>');
                } else if (!needsArrow && $existingArrow.length > 0) {
                    // Don't need arrow but have one - remove it
                    $existingArrow.remove();
                }

                // Handle "Suivant" button based on validation requirement
                const $nextButton = this.$tooltip.find('#tutorial-next');
                if (requiresValidation) {
                    // Hide button if it exists
                    $nextButton.hide();
                } else {
                    // Show button if it exists, or create it if it doesn't
                    if ($nextButton.length > 0) {
                        $nextButton.show();
                        // Re-attach click handler in case it was lost
                        $nextButton.off('click').on('click', function(e) {
                            e.stopPropagation();
                            if (window.tutorialUI && window.tutorialUI.currentSession) {
                                window.tutorialUI.next({ element_clicked: 'tutorial_next' }, false, true);
                            }
                        });
                    } else {
                        // Button doesn't exist, create it
                        const $newButton = $(`
                            <button id="tutorial-next" class="btn-tutorial-primary">
                                Suivant →
                            </button>
                        `);
                        // Add direct click handler (backup for delegated handler)
                        $newButton.on('click', function(e) {
                            e.stopPropagation();
                            if (window.tutorialUI && window.tutorialUI.currentSession) {
                                window.tutorialUI.next({ element_clicked: 'tutorial_next' }, false, true);
                            }
                        });
                        this.$tooltip.find('.tooltip-content').append($newButton);
                    }
                }

                // Remove any error messages
                $('.tooltip-error').remove();

                // Reset dragged position if target or position changed
                const targetChanged = this.currentTargetSelector !== targetSelector;
                const positionChanged = this.currentPosition !== position;
                if (targetChanged || positionChanged) {
                    this.draggedPosition = null;
                }

                // Store current target and position for repositioning
                this.currentTargetSelector = targetSelector;
                this.currentPosition = position;

                // Wait for target element to be ready if specified
                if (targetSelector) {
                    await this.waitForElementReady(targetSelector);
                }

                // Clear all positioning CSS from previous step (especially transforms!)
                // Then make tooltip visible but invisible (for dimension calculation)
                this.$tooltip.css({
                    display: 'block',
                    visibility: 'hidden',
                    opacity: 0,
                    transform: 'none',  // Clear any transforms from centered positions
                    top: 'auto',
                    left: 'auto',
                    bottom: 'auto',
                    right: 'auto'
                });

                // Wait for CSS to apply and browser to render
                await new Promise(resolve => requestAnimationFrame(resolve));

                // Position tooltip (now with correct dimensions and applied CSS)
                this.repositionTooltip();

                // Debug: Log tooltip and target positions after repositioning
                if (targetSelector) {
                    const $target = $(targetSelector);
                    if ($target.length > 0) {
                        const targetRect = $target[0].getBoundingClientRect();
                        const tooltipRect = this.$tooltip[0].getBoundingClientRect();
                    }
                }

                // Now hide it properly before fading in
                this.$tooltip.css({
                    display: 'none',
                    visibility: 'visible',
                    opacity: 1
                });

                // Setup MutationObserver to track DOM changes and reposition tooltip
                this.setupRepositionObserver();

                // Enable dragging for center-positioned tooltips on desktop
                this.setupDragging();

                // Fade in tooltip
                if (this.$tooltip) {
                    this.$tooltip.fadeIn(300);
                }
            };

            // Check if tooltip is currently visible
            if (this.$tooltip.is(':visible')) {
                // Tooltip is visible - fade out first, then update
                await new Promise(resolve => {
                    // Stop any pending animations (fixes queue conflicts with hide() method)
                    this.$tooltip.stop(true, false).fadeOut(150, resolve);
                });
            } else {
            }

            // Now update the tooltip (it's hidden at this point)
            await updateTooltip();

            return; // Exit early - rest is handled above
        } else {
            // Create new tooltip
            // Only create arrow if NOT centered (center tooltips don't need arrows)
            const arrowHtml = position !== 'center' && position !== 'center-top' && position !== 'center-bottom' ? '<div class="tooltip-arrow"></div>' : '';
            // Only show "Suivant" button if validation is NOT required
            const nextButtonHtml = requiresValidation ? '' : `
                <button id="tutorial-next" class="btn-tutorial-primary">
                    Suivant →
                </button>
            `;

            this.$tooltip = $(`
                <div class="tutorial-tooltip ${position}">
                    ${arrowHtml}
                    <div class="tooltip-content">
                        <h3 class="tooltip-title">${title}</h3>
                        <div class="tooltip-text">${text}</div>
                        ${nextButtonHtml}
                    </div>
                </div>
            `);

            $('body').append(this.$tooltip);

            // Add direct click handler to the Next button (backup for delegated handler)
            this.$tooltip.find('#tutorial-next').on('click', function(e) {
                e.stopPropagation();
                if (window.tutorialUI && window.tutorialUI.currentSession) {
                    window.tutorialUI.next({ element_clicked: 'tutorial_next' }, false, true);
                }
            });

            // Store current target and position for repositioning
            this.currentTargetSelector = targetSelector;
            this.currentPosition = position;

            // Wait for target element to be ready if specified
            if (targetSelector) {
                await this.waitForElementReady(targetSelector);
            }

            // Make tooltip visible but invisible (for dimension calculation)
            // Keep it this way until after positioning
            this.$tooltip.css({
                display: 'block',
                visibility: 'hidden',
                opacity: 0
            });

            // Wait for CSS to apply and browser to render
            await new Promise(resolve => requestAnimationFrame(resolve));

            // Position tooltip (now with correct dimensions and applied CSS)
            this.repositionTooltip();

            // Debug: Log tooltip and target positions after repositioning
            if (targetSelector) {
                const $target = $(targetSelector);
                if ($target.length > 0) {
                    const targetRect = $target[0].getBoundingClientRect();
                    const tooltipRect = this.$tooltip[0].getBoundingClientRect();

                    // Monitor if target position changes after we positioned the tooltip
                    setTimeout(() => {
                        const newTargetRect = $target[0].getBoundingClientRect();
                        if (newTargetRect.left !== targetRect.left || newTargetRect.top !== targetRect.top) {
                            console.warn(`[TutorialTooltip] TARGET MOVED AFTER POSITIONING! Was: (${targetRect.left}, ${targetRect.top}), Now: (${newTargetRect.left}, ${newTargetRect.top})`);
                        }
                    }, 500);
                }
            }

            // Now hide it properly before fading in
            this.$tooltip.css({
                display: 'none',
                visibility: 'visible',
                opacity: 1
            });

            // Setup MutationObserver to track DOM changes and reposition tooltip
            this.setupRepositionObserver();

            // Enable dragging for center-positioned tooltips on desktop
            this.setupDragging();

            // Fade in tooltip
            if (this.$tooltip) {
                this.$tooltip.fadeIn(300);
            }
        }

    }

    /**
     * Wait for an element to be ready (visible, positioned, and stable)
     *
     * @param {string} selector CSS selector for target element
     * @param {number} maxWaitMs Maximum time to wait in milliseconds
     * @returns {Promise<jQuery>} Promise that resolves when element is ready
     */
    waitForElementReady(selector, maxWaitMs = 2000) {
        return new Promise((resolve) => {
            const startTime = Date.now();
            let lastWidth = 0;
            let lastHeight = 0;
            let lastTop = 0;
            let lastLeft = 0;
            let stableCount = 0;
            const requiredStableFrames = 3; // Increased from 2 to 3 for better reliability

            const checkElement = () => {
                const $element = $(selector);

                // Element doesn't exist yet
                if ($element.length === 0) {
                    if (Date.now() - startTime < maxWaitMs) {
                        requestAnimationFrame(checkElement);
                    } else {
                        console.warn(`[TutorialTooltip] Element ${selector} not found after ${maxWaitMs}ms`);
                        resolve(null);
                    }
                    return;
                }

                // Get element dimensions and position
                const rect = $element[0].getBoundingClientRect();
                const width = rect.width;
                const height = rect.height;
                const top = rect.top;
                const left = rect.left;
                const isVisible = $element.is(':visible') && width > 0 && height > 0;

                if (!isVisible) {
                    // Element exists but not visible yet
                    if (Date.now() - startTime < maxWaitMs) {
                        requestAnimationFrame(checkElement);
                    } else {
                        console.warn(`[TutorialTooltip] Element ${selector} not visible after ${maxWaitMs}ms`);
                        resolve($element); // Return anyway, might work
                    }
                    return;
                }

                // Check if both dimensions AND position are stable (not changing)
                const dimensionsStable = (width === lastWidth && height === lastHeight);
                const positionStable = (top === lastTop && left === lastLeft);

                if (dimensionsStable && positionStable) {
                    stableCount++;
                    // Wait for N consecutive stable frames to ensure everything is settled
                    if (stableCount >= requiredStableFrames) {
                        resolve($element);
                        return;
                    }
                } else {
                    // Reset counter if anything changed
                    if (stableCount > 0) {
                    }
                    stableCount = 0;
                    lastWidth = width;
                    lastHeight = height;
                    lastTop = top;
                    lastLeft = left;
                }

                // Continue checking
                if (Date.now() - startTime < maxWaitMs) {
                    requestAnimationFrame(checkElement);
                } else {
                    console.warn(`[TutorialTooltip] Element ${selector} not fully stable after ${maxWaitMs}ms, using anyway - final: ${width}x${height} at (${left}, ${top})`);
                    resolve($element);
                }
            };

            // Start checking on next frame
            requestAnimationFrame(checkElement);
        });
    }

    /** A phone, upright or sideways: same test as css/tutorial/tutorial.css. */
    static isCompact() {
        return window.matchMedia('(max-width: 768px), (max-height: 500px) and (orientation: landscape)').matches;
    }

    /**
     * Reposition tooltip based on current target
     */
    repositionTooltip() {
        if (!this.$tooltip) {
            return;
        }

        /* Phones: the stylesheet pins the tooltip to the bottom edge. The
         * other places it may take are classes; it goes where it covers the
         * least of the target (and, on the board, of the path to it). */
        if (TutorialTooltip.isCompact()) {
            const $target = this.currentTargetSelector ? $(this.currentTargetSelector) : $();
            const zones = $target.length ? this.keepClearZones($target) : [];
            const places = ['', 'mobile-top'];
            if (window.innerWidth > window.innerHeight) {
                places.push('mobile-left', 'mobile-left mobile-top');
            }
            let best = '';
            let bestCovered = Infinity;
            for (const place of places) {
                this.$tooltip.removeClass('mobile-top mobile-left').addClass(place);
                const covered = TutorialTooltip.coveredArea(this.$tooltip[0].getBoundingClientRect(), zones);
                if (covered < bestCovered) {
                    best = place;
                    bestCovered = covered;
                }
            }
            this.$tooltip.removeClass('mobile-top mobile-left').addClass(best);
            return;
        }

        if (this.currentTargetSelector) {
            const $target = $(this.currentTargetSelector);
            if ($target.length > 0) {
                const effectivePos = this.clearSide(this.currentPosition, $target);
                // Sync the position class on the tooltip so the arrow
                // (CSS-driven by .top / .bottom / .left / .right /
                // .center-top / .center-bottom) follows the flip.
                if (effectivePos !== this.currentPosition) {
                    this.$tooltip
                        .removeClass('top bottom left right center center-top center-bottom')
                        .addClass(effectivePos);
                }
                this.positionNear($target, effectivePos);
            } else {
                // Target not found, center it with correct vertical alignment
                this.applyCenterPosition(this.currentPosition);
            }
        } else {
            // No target, use center position with correct vertical alignment
            this.applyCenterPosition(this.currentPosition);
        }
    }

    /**
     * The side to place the tooltip on: the configured one when its tooltip
     * leaves the keep-clear zone free, else the opposite side, then the two
     * others; failing that, the side covering the least of the zone and of
     * the off-screen area. Centred positions are kept as configured.
     */
    clearSide(position, $target) {
        const opposite = { top: 'bottom', bottom: 'top', left: 'right', right: 'left' };
        if (!(position in opposite)) {
            return position;
        }
        const zones = this.keepClearZones($target);
        const rect = $target[0].getBoundingClientRect();
        const w = this.$tooltip.outerWidth();
        const h = this.$tooltip.outerHeight();
        const screen = { left: 0, top: 0, right: window.innerWidth, bottom: window.innerHeight };

        const sides = [position, opposite[position], ...Object.keys(opposite).filter(s => s !== position && s !== opposite[position])];
        let best = position;
        let bestCost = Infinity;
        for (const side of sides) {
            const { top, left } = this.nearCoords(rect, side, w, h);
            const box = { left, top, right: left + w, bottom: top + h };
            const offScreen = w * h - TutorialTooltip.overlapArea(box, screen);
            const cost = TutorialTooltip.coveredArea(box, zones) + offScreen;
            if (cost === 0) {
                return side;
            }
            if (cost < bestCost) {
                best = side;
                bestCost = cost;
            }
        }
        return best;
    }

    /**
     * What the tooltip must not cover, as separate rects: the target and,
     * for a board cell, the player's character and every cell between them
     * (a shortest path on the grid stays inside the box spanning both),
     * then each padded highlight (the ring of cells the player may walk
     * to). Kept apart: one box spanning a top-bar target and a board ring
     * would cover the whole screen and leave no clear side.
     */
    keepClearZones($target) {
        const t = $target[0].getBoundingClientRect();
        const zone = { left: t.left, top: t.top, right: t.right, bottom: t.bottom };
        const $view = $('#view');
        const player = document.getElementById('current-player-avatar');
        if (player && $view.length && $.contains($view[0], $target[0])) {
            const playerRect = player.getBoundingClientRect();
            zone.left = Math.min(zone.left, playerRect.left);
            zone.top = Math.min(zone.top, playerRect.top);
            zone.right = Math.max(zone.right, playerRect.right);
            zone.bottom = Math.max(zone.bottom, playerRect.bottom);
        }
        return [zone, ...(window.tutorialUI?.highlighter?.paddedZones() ?? [])];
    }

    /** Area of box covering any of the zones (overlaps between zones counted twice). */
    static coveredArea(box, zones) {
        return zones.reduce((sum, zone) => sum + TutorialTooltip.overlapArea(box, zone), 0);
    }

    static overlapArea(a, b) {
        const w = Math.min(a.right, b.right) - Math.max(a.left, b.left);
        const h = Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top);
        return w > 0 && h > 0 ? w * h : 0;
    }

    /**
     * Apply center positioning based on position string
     * @param {string} position Position string (e.g., 'center', 'center-top', 'center-bottom')
     */
    applyCenterPosition(position) {
        let verticalAlign = 'center';

        if (position === 'center-top') {
            verticalAlign = 'top';
        } else if (position === 'center-bottom') {
            verticalAlign = 'bottom';
        }

        this.positionCenter(verticalAlign);
    }

    /**
     * Setup MutationObserver to reposition tooltip when DOM changes
     */
    setupRepositionObserver() {
        // Untrack previous if exists
        if (this.trackingId) {
            this.positionManager.untrack(this.trackingId);
            this.trackingId = null;
        }

        // Always track for window resize (even centered tooltips can be affected by viewport changes)
        // Only skip if no tooltip exists
        if (!this.$tooltip) {
            return;
        }

        // Use shared position manager for automatic repositioning
        this.trackingId = `tooltip_${Date.now()}`;
        this.positionManager.track(this.trackingId, this.$tooltip, () => {
            this.repositionTooltip();
        });
    }

    /**
     * Make the tooltip draggable on desktop. Originally limited to
     * center-positioned tooltips; widened to all positions because
     * playtester reported anchored tooltips landing right on top of
     * the path the player needed to click (e.g. arriving at a tree
     * from the south found the tooltip parked on the south tile).
     * Dragging now works for any tooltip; auto-repositioning still
     * happens until the user starts dragging — once dragged, the
     * stored position holds.
     */
    setupDragging() {
        if (!this.$tooltip) {
            return;
        }

        // Touch devices don't get drag — same intent as before; tap
        // targets are tight on mobile, hold-to-drag would steal taps.
        const isDesktop = !TutorialTooltip.isCompact();
        if (!isDesktop) {
            this.$tooltip.removeClass('draggable');
            return;
        }

        // Add draggable class for cursor styling
        this.$tooltip.addClass('draggable');

        // Remove previous drag handlers if they exist
        this.$tooltip.off('mousedown.drag');

        // Add drag handlers
        this.$tooltip.on('mousedown.drag', (e) => {
            // Only drag from title or tooltip content, not buttons
            if ($(e.target).is('button') || $(e.target).closest('button').length > 0) {
                return;
            }

            this.isDragging = true;
            this.dragStartX = e.clientX;
            this.dragStartY = e.clientY;

            // Get current position
            const tooltipRect = this.$tooltip[0].getBoundingClientRect();
            const tooltipLeft = tooltipRect.left;
            const tooltipTop = tooltipRect.top;

            // Add dragging class for cursor feedback
            this.$tooltip.addClass('dragging');

            // Mouse move handler
            const onMouseMove = (moveEvent) => {
                if (!this.isDragging) return;

                const deltaX = moveEvent.clientX - this.dragStartX;
                const deltaY = moveEvent.clientY - this.dragStartY;

                const newLeft = tooltipLeft + deltaX;
                const newTop = tooltipTop + deltaY;

                // Apply new position
                this.$tooltip.css({
                    position: 'fixed',
                    left: `${newLeft}px`,
                    top: `${newTop}px`,
                    transform: 'none' // Remove center transform
                });

                // Store dragged position
                this.draggedPosition = { left: newLeft, top: newTop };
            };

            // Mouse up handler
            const onMouseUp = () => {
                this.isDragging = false;
                this.$tooltip.removeClass('dragging');
                $(document).off('mousemove.drag mouseup.drag');
            };

            // Attach document-level handlers
            $(document).on('mousemove.drag', onMouseMove);
            $(document).on('mouseup.drag', onMouseUp);

            e.preventDefault(); // Prevent text selection
        });

    }

    /**
     * Show error message
     */
    showError(error, hint = null) {
        // Clear existing error timeout
        if (this.errorTimeout) {
            clearTimeout(this.errorTimeout);
        }

        // Add error message to existing tooltip
        if (this.$tooltip) {
            // Remove existing error
            $('.tooltip-error').remove();

            const errorHtml = `
                <div class="tooltip-error">
                    <strong>❌ ${error}</strong>
                    ${hint ? `<p>${hint}</p>` : ''}
                </div>
            `;

            this.$tooltip.find('.tooltip-text').after(errorHtml);

            // Auto-dismiss after 5 seconds
            this.errorTimeout = setTimeout(() => {
                $('.tooltip-error').fadeOut(() => $('.tooltip-error').remove());
            }, 5000);
        }

    }

    /**
     * Hide tooltip
     */
    hide() {
        if (this.$tooltip) {
            // Remove drag handlers
            this.$tooltip.off('mousedown.drag');
            $(document).off('mousemove.drag mouseup.drag');

            this.$tooltip.fadeOut(200, () => {
                this.$tooltip.remove();
                this.$tooltip = null;
            });
        }

        if (this.errorTimeout) {
            clearTimeout(this.errorTimeout);
            this.errorTimeout = null;
        }

        // Untrack from position manager
        if (this.trackingId) {
            this.positionManager.untrack(this.trackingId);
            this.trackingId = null;
        }

        // Clear target tracking and drag state
        this.currentTargetSelector = null;
        this.currentPosition = 'center';
        this.isDragging = false;
        this.draggedPosition = null; // Reset dragged position for next tooltip
    }

    /**
     * Position tooltip near target element
     */
    positionNear($target, position) {
        // If user has dragged the tooltip out of the way, keep it
        // there — auto-reposition would un-do the move and shove the
        // tooltip back over whatever it was covering.
        if (this.draggedPosition) {
            this.$tooltip.css({
                position: 'fixed',
                left: `${this.draggedPosition.left}px`,
                top: `${this.draggedPosition.top}px`,
                transform: 'none',
                bottom: 'auto',
                right: 'auto'
            });
            return;
        }

        if (!['top', 'bottom', 'left', 'right'].includes(position)) {
            this.applyCenterPosition(position);
            return;
        }

        const { top, left } = this.nearCoords($target[0].getBoundingClientRect(), position, this.$tooltip.outerWidth(), this.$tooltip.outerHeight());

        // Apply position - clear all position properties to avoid conflicts
        // Use 'fixed' to be consistent with CSS and avoid scroll offset issues
        this.$tooltip.css({
            position: 'fixed',
            top: `${top}px`,
            left: `${left}px`,
            bottom: 'auto',   // Clear bottom to prevent stretching
            right: 'auto',    // Clear right to prevent stretching
            width: 'auto',    // Clear width
            height: 'auto'    // Clear height
        });
    }

    /**
     * Viewport coordinates of a w x h tooltip on `position` side of `rect`,
     * kept on screen horizontally and below the top edge (not above the
     * bottom one, so it does not jump when the viewport height changes).
     */
    nearCoords(rect, position, w, h) {
        let top, left;
        switch (position) {
            case 'top':
                top = rect.top - h - 20;
                left = rect.left + rect.width / 2 - w / 2;
                break;
            case 'bottom':
                top = rect.top + rect.height + 20;
                left = rect.left + rect.width / 2 - w / 2;
                break;
            case 'left':
                top = rect.top + rect.height / 2 - h / 2;
                left = rect.left - w - 20;
                break;
            default: /* right: extra spacing keeps the neighbouring tiles visible */
                top = rect.top + rect.height / 2 - h / 2;
                left = rect.left + rect.width + 80;
        }
        left = Math.max(10, Math.min(left, window.innerWidth - w - 10));
        top = Math.max(10, top);

        return { top, left };
    }

    /**
     * Position tooltip at center of screen (truly centered, doesn't block specific elements)
     * If user has dragged the tooltip, preserve that position
     *
     * @param {string} verticalAlign Vertical alignment: 'center', 'top', 'bottom'
     */
    positionCenter(verticalAlign = 'center') {
        // If tooltip has been manually dragged, keep it there
        if (this.draggedPosition) {
            this.$tooltip.css({
                position: 'fixed',
                left: `${this.draggedPosition.left}px`,
                top: `${this.draggedPosition.top}px`,
                transform: 'none',
                bottom: 'auto',
                right: 'auto',
                width: 'auto',
                height: 'auto'
            });
        } else {
            // Position based on vertical alignment
            let css = {
                position: 'fixed',
                left: '50%',
                bottom: 'auto',
                right: 'auto',
                width: 'auto',
                height: 'auto'
            };

            switch(verticalAlign) {
                case 'top':
                    // Position near top with fixed pixel offset for predictability
                    css.top = '80px';
                    css.transform = 'translate(-50%, 0)';
                    break;

                case 'bottom':
                    // Position near bottom using top offset to ensure visibility
                    // Use calc to position from bottom while keeping it on-screen
                    css.top = 'auto';
                    css.bottom = '80px';
                    css.transform = 'translateX(-50%)';
                    break;

                case 'center':
                default:
                    // True center - both horizontally and vertically
                    css.top = '50%';
                    css.transform = 'translate(-50%, -50%)';
                    break;
            }

            this.$tooltip.css(css);
        }
    }

    /**
     * Update tooltip text (without repositioning)
     */
    updateText(text) {
        if (this.$tooltip) {
            this.$tooltip.find('.tooltip-text').html(text);
        }
    }

    /**
     * Enable/disable next button
     */
    enableNext(enabled = true) {
        if (this.$tooltip) {
            $('#tutorial-next').prop('disabled', !enabled);
        }
    }
}

// Export for global use
window.TutorialTooltip = TutorialTooltip;
