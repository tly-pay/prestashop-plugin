/**
 * Opens the TLY Pay consent page in a popup and returns the result to this back office tab.
 *
 * The app window is cross-origin and severs its opener, so the back office result page (same
 * origin as this tab) relays the result through BroadcastChannel and localStorage instead. The
 * same Cross-Origin-Opener-Policy hides the popup state (`popup.closed` turns true while it is
 * still open), so this tab only waits for the relayed result. When the popup is blocked the form
 * submits and the full-page flow continues in this tab.
 */
( function () {
    const config = window.tlypayPsConnect;
    if ( ! config ) {
        return;
    }

    function resultUrl( result, retry ) {
        const url = new URL( config.settingsUrl, window.location.href );
        url.searchParams.set( 'tly_result', result );
        url.searchParams.set( 'tly_retry', retry || '' );
        return url.href;
    }

    let attempt = '';

    function handle( message ) {
        if (
            ! message || ! attempt || message.attempt !== attempt ||
            message.type !== config.resultType ||
            typeof message.result !== 'string'
        ) {
            return;
        }
        attempt = '';
        window.location.assign(
            resultUrl(
                message.result,
                typeof message.retry === 'string' ? message.retry : ''
            )
        );
    }

    function broadcast( message ) {
        try {
            new window.BroadcastChannel( config.channel ).postMessage(
                message
            );
        } catch {
            // Relay through storage below.
        }
        try {
            window.localStorage.setItem(
                config.storageKey,
                JSON.stringify( { ...message, at: Date.now() } )
            );
        } catch {
            // Storage may be unavailable; the result link still works.
        }
    }

    // A popup that landed on the settings page itself still reports back and closes.
    const params = new URLSearchParams( window.location.search );
    if ( window.name === config.windowName && params.has( 'tly_result' ) ) {
        broadcast( {
            type: config.resultType,
            result: params.get( 'tly_result' ) || '',
            attempt: ( params.get( 'tly_state' ) || '' ).slice( 0, 16 ),
            retry: params.get( 'tly_retry' ) || '',
        } );
        try {
            window.close();
        } catch {
            // The page keeps its return link when closing is refused.
        }
        return;
    }

    if ( 'BroadcastChannel' in window ) {
        new window.BroadcastChannel( config.channel ).onmessage = ( event ) =>
            handle( event.data );
    }
    window.addEventListener( 'storage', ( event ) => {
        if ( event.key !== config.storageKey || ! event.newValue ) {
            return;
        }
        try {
            handle( JSON.parse( event.newValue ) );
        } catch {
            // Ignore foreign storage values.
        }
    } );

    const form = document.getElementById( 'tlypay-ps-connect-form' );
    const links = document.querySelectorAll( '.tlypay-ps-connect-link' );
    if ( ! form && links.length === 0 ) {
        return;
    }
    const status = document.getElementById( 'tlypay-ps-connect-status' );

    function openPopup( event ) {
        attempt = '';
        if ( ! window.crypto?.getRandomValues ) {
            return;
        }
        const bytes = window.crypto.getRandomValues( new Uint8Array( 8 ) );
        const nonce = Array.from( bytes, ( byte ) => byte.toString( 16 ).padStart( 2, '0' ) ).join( '' );
        const url = new URL( config.connectUrl, window.location.href );
        url.searchParams.set( 'tly_attempt', nonce );
        const popup = window.open(
            url.href,
            config.windowName + '-' + nonce,
            config.features
        );
        if ( ! popup ) {
            return;
        }
        attempt = nonce;
        event.preventDefault();
        if ( status ) {
            status.hidden = false;
        }
        popup.focus();
    }

    if ( form ) {
        form.addEventListener( 'submit', openPopup );
    }
    links.forEach( ( link ) => link.addEventListener( 'click', openPopup ) );
} )();
