/**
 * Checkout appearance panel on Orders > TLY Pay > Settings.
 *
 * Every control is a real form field that saves without this script. The script keeps the panel
 * live before anything is saved: the preview, the note about chosen coins the store does not
 * accept, the summary and helper lines of the text settings, and the Save button, which is
 * enabled only while the controls differ from the saved state.
 *
 * The frame loads the preview page of this shop (the payment option row in the theme's own
 * checkout styling, opened with a token signed for this employee) with the title, the checked marks
 * and the coin names switch, debounced. Until the frame shows that page, or when it cannot (no
 * token, another origin, an expired token), the plain fallback (title, icons and coin names) stays
 * visible instead of an empty frame.
 */
( function () {
    const DEBOUNCE_MS = 300;
    const TIMEOUT_MS = 10000;
    const MAX_HEIGHT = 480;
    const MARKER_ID = 'tlypay-ps-preview';

    function init() {
        const config = window.tlypayPsAppearance;
        const form = document.getElementById( 'tlypay-ps-appearance-form' );
        const frame = document.getElementById( 'tlypay-ps-preview-frame' );
        const fallback = document.getElementById(
            'tlypay-ps-preview-fallback'
        );
        if ( ! config || ! form || ! frame || ! fallback ) {
            return;
        }
        const text = config.text || {};
        const byId = ( name ) =>
            document.getElementById( 'tlypay-ps-appearance-' + name );
        // The tiles are grouped by store acceptance; data-order is the order checkout shows the icons in.
        const boxes = Array.from(
            form.querySelectorAll( 'input[name="checkout_icons[]"]' )
        ).sort(
            ( a, b ) => Number( a.dataset.order ) - Number( b.dataset.order )
        );
        const title = byId( 'title' );
        const names = byId( 'names' );
        const save = byId( 'save' );
        const fallbackTitle = fallback.querySelector(
            '.tlypay-ps-preview__title'
        );
        const fallbackIcons = fallback.querySelector(
            '.tlypay-ps-preview__icons'
        );
        const fallbackNames = fallback.querySelector(
            '.tlypay-ps-preview__names'
        );
        let debounce;
        let deadline;
        let requested;

        const checked = () => boxes.filter( ( box ) => box.checked );
        const labels = ( items ) => items.map( ( box ) => box.dataset.label );
        // An empty title means the default one, which the field shows as its placeholder.
        const effectiveTitle = ( value ) => value.trim() || title.placeholder;
        const fill = ( pattern, values ) =>
            Object.keys( values ).reduce(
                ( result, key ) => result.split( key ).join( values[ key ] ),
                String( pattern )
            );
        const set = ( element, value ) => {
            if ( element ) {
                element.textContent = value;
            }
        };
        const show = ( element, visible ) => {
            if ( element ) {
                element.hidden = ! visible;
            }
        };

        // Joins a list with the translated patterns the server uses (CheckoutAppearance::join()).
        function list( items ) {
            return items.slice( 1 ).reduce(
                ( joined, item, index, rest ) =>
                    index === rest.length - 1
                        ? fill( text.listLast, {
                              '%list%': joined,
                              '%last%': item,
                          } )
                        : fill( text.listBetween, {
                              '%list%': joined,
                              '%next%': item,
                          } ),
                items[ 0 ] || ''
            );
        }

        // The sentence under the title: the icons shown, or the coins the store accepts without any.
        function coinNames() {
            const shown = checked();
            const named = shown.length
                ? shown
                : boxes.filter( ( box ) => box.dataset.accepted === '1' );
            return fill( text.coinNames, {
                '%coins%': list( labels( named ) ),
            } );
        }

        function showFallback() {
            frame.hidden = true;
            fallback.hidden = false;
        }

        function renderFallback() {
            if ( title ) {
                set( fallbackTitle, effectiveTitle( title.value ) );
            }
            if ( fallbackIcons ) {
                fallbackIcons.replaceChildren(
                    ...checked().map( ( box ) => {
                        const image = document.createElement( 'img' );
                        image.src = box.dataset.src;
                        image.alt = box.dataset.label;
                        image.width = 24;
                        image.height = 24;
                        return image;
                    } )
                );
            }
            set( fallbackNames, coinNames() );
            show( fallbackNames, !! names && names.checked );
        }

        // One note at most: chosen coins the store does not accept, or no icon at all.
        function renderNotes() {
            const shown = checked();
            const off = labels(
                shown.filter( ( box ) => box.dataset.accepted !== '1' )
            );
            const warnText = byId( 'warn-text' );
            if ( warnText && off.length ) {
                const [ before, after = '' ] = String(
                    off.length === 1 ? text.noteOne : text.noteMany
                ).split( '%coins%' );
                const coins = document.createElement( 'b' );
                coins.textContent = list( off );
                warnText.replaceChildren( before, coins, after );
            }
            show( byId( 'warn' ), off.length > 0 );
            show( byId( 'none' ), shown.length === 0 );
        }

        // The summary of the collapsed text settings, the title counter and the switch helper line.
        function renderText() {
            if ( title ) {
                const shownTitle = effectiveTitle( title.value );
                set( byId( 'values-title' ), shownTitle );
                set(
                    byId( 'title-count' ),
                    title.value.length + '/' + title.maxLength
                );
                show( byId( 'title-reset' ), shownTitle !== title.placeholder );
            }
            if ( names ) {
                set(
                    byId( 'values-names' ),
                    names.checked ? text.namesShown : text.namesHidden
                );
            }
            set(
                byId( 'names-example' ),
                fill( text.adds, { '%text%': coinNames() } )
            );
        }

        // Save is offered only while the controls differ from the saved state the page was rendered with.
        function renderDirty() {
            const dirty =
                boxes.some( ( box ) => box.checked !== box.defaultChecked ) ||
                ( !! title &&
                    effectiveTitle( title.value ) !==
                        effectiveTitle( title.defaultValue ) ) ||
                ( !! names && names.checked !== names.defaultChecked );
            if ( save ) {
                save.disabled = ! dirty;
            }
            set( byId( 'status' ), dirty ? text.unsaved : '' );
        }

        function render() {
            renderFallback();
            renderNotes();
            renderText();
            renderDirty();
        }

        // The preview page carries the marker element; a refusal, an error page or another origin
        // does not, or cannot be read, and keeps the fallback.
        function loaded() {
            window.clearTimeout( deadline );
            let marker = null;
            try {
                marker = frame.contentDocument
                    ? frame.contentDocument.getElementById( MARKER_ID )
                    : null;
            } catch {
                marker = null;
            }
            if ( ! marker ) {
                showFallback();
                return;
            }
            // Show the frame before measuring: a hidden frame has no layout, so its row measures 0.
            frame.hidden = false;
            fallback.hidden = true;
            // The style height includes the frame's own border, which the row must not lose to a scrollbar.
            const border = Math.max(
                0,
                ( frame.offsetHeight || 0 ) - ( frame.clientHeight || 0 )
            );
            frame.style.height =
                Math.min(
                    Math.ceil( marker.getBoundingClientRect().bottom ) + border,
                    MAX_HEIGHT
                ) + 'px';
        }

        function load() {
            // Without a signed preview URL the fallback is the preview.
            if ( ! config.previewUrl ) {
                return;
            }
            const url = new URL( config.previewUrl, window.location.href );
            url.searchParams.set(
                'tly_marks',
                checked()
                    .map( ( box ) => box.value )
                    .join( ',' )
            );
            if ( names ) {
                url.searchParams.set( 'tly_names', names.checked ? '1' : '0' );
            }
            if ( title ) {
                url.searchParams.set( 'tly_title', title.value );
            }
            // A change that was undone, or a field left without a change, needs no reload.
            if ( url.toString() === requested ) {
                return;
            }
            requested = url.toString();
            window.clearTimeout( deadline );
            deadline = window.setTimeout( showFallback, TIMEOUT_MS );
            frame.src = requested;
        }

        // Checking a tile, typing in the title and the switch update the panel at once and reload the frame after a pause.
        function changed( event ) {
            if (
                ! boxes.includes( event.target ) &&
                event.target !== title &&
                event.target !== names
            ) {
                return;
            }
            render();
            window.clearTimeout( debounce );
            debounce = window.setTimeout( load, DEBOUNCE_MS );
        }

        frame.addEventListener( 'load', loaded );
        form.addEventListener( 'change', changed );
        form.addEventListener( 'input', changed );

        const reset = byId( 'title-reset' );
        if ( reset && title ) {
            reset.addEventListener( 'click', () => {
                title.value = title.placeholder;
                changed( { target: title } );
                title.focus();
            } );
        }

        // Sync submits its own form and reloads the page; until then the button shows it is working.
        const syncForm = document.getElementById(
            'tlypay-ps-appearance-sync-form'
        );
        const sync = byId( 'sync' );
        const syncLabel = sync
            ? sync.querySelector( '.tlypay-ps-appearance__sync-label' )
            : null;
        if ( syncForm && sync && syncLabel ) {
            const idle = syncLabel.textContent;
            const busy = ( on ) => {
                sync.disabled = on;
                sync.classList.toggle( 'is-busy', on );
                syncLabel.textContent = on ? text.syncing : idle;
            };
            syncForm.addEventListener( 'submit', () => busy( true ) );
            // A page restored from the back/forward cache is no longer submitting.
            window.addEventListener( 'pageshow', ( event ) => {
                if ( event.persisted ) {
                    busy( false );
                }
            } );
        }

        render();
        load();
    }

    // The back office may load this script before the panel markup.
    if ( document.readyState === 'loading' ) {
        document.addEventListener( 'DOMContentLoaded', init );
    } else {
        init();
    }
} )();
