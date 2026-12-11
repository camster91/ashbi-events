/**
 * Shared by the browser tests. WP_CLI holds the words that reach WP-CLI; ASHBEV_URL the site.
 */
const { execFileSync } = require( 'node:child_process' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright' );

const base = process.env.ASHBEV_URL || 'http://localhost:8888';
const shots = path.join( __dirname, '..', 'browser-results' );
fs.mkdirSync( shots, { recursive: true } );
let failed = 0;
let passed = 0;

function ok( good, name ) {
	if ( good ) {
		passed++;
	} else {
		failed++;
		console.error( 'FAIL ' + name );
	}
}

/** Run PHP in WordPress; gives what it printed after the mark. */
function php( code ) {
	const out = execFileSync( process.env.WP_CLI.split( ' ' )[ 0 ], [ ...process.env.WP_CLI.split( ' ' ).slice( 1 ), 'wp', 'eval', `wp_set_current_user( 1 ); echo "@@"; ${ code } echo "@@";` ], { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'pipe' ] } );
	return out.split( '@@' )[ 1 ];
}

/** No events or guests. */
function wipe() {
	php( 'global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}ashbev_guests" ); foreach ( get_posts( array( "post_type" => "ashbev_event", "post_status" => array( "any", "trash" ), "numberposts" => -1 ) ) as $p ) { wp_delete_post( $p->ID, true ); } update_option( "timezone_string", "UTC" );' );
}

async function axe( page, name, include, options = {} ) {
	await page.evaluate( fs.readFileSync( require.resolve( 'axe-core/axe.min.js' ), 'utf8' ) );
	const bad = await page.evaluate( ( [ inc, opt ] ) => window.axe.run( inc || document, opt ).then( ( r ) => r.violations.map( ( v ) => v.id + ': ' + v.nodes.slice( 0, 4 ).map( ( n ) => n.target.join( ' ' ) + ' ' + ( n.any[ 0 ]?.message || '' ) ).join( ' | ' ) ) ), [ include, options ] );
	ok( bad.length === 0, name + ' (axe)\n  ' + bad.join( '\n  ' ) );
}

async function noSideways( page, name ) {
	const over = await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth );
	ok( over <= 1, `${ name }: no sideways scrolling (${ over }px)` );
}

async function signIn( page, user = 'admin', pass = 'password' ) {
	await page.goto( base + '/wp-login.php' );
	await page.fill( '#user_login', user );
	await page.fill( '#user_pass', pass );
	await page.click( '#wp-submit' );
	await page.waitForURL( /wp-admin/ );
}

/** Run a test: gives it a browser, prints the score, sets the exit code. */
function run( test ) {
	( async () => {
		const browser = await chromium.launch( process.env.ASHBEV_CHROME ? { executablePath: process.env.ASHBEV_CHROME } : {} );
		// WordPress animates between screens, which can freeze a browser with no window. Ask for less motion.
		const open = browser.newContext.bind( browser );
		browser.newContext = ( options ) => open( { reducedMotion: 'reduce', ...options } );
		try {
			await test( browser );
		} catch ( e ) {
			failed++;
			console.error( e );
			for ( const context of browser.contexts() ) {
				for ( const page of context.pages() ) {
					console.error( 'at ' + page.url() );
					await page.screenshot( { path: path.join( shots, 'crash.png' ) } ).catch( () => {} );
				}
			}
		}
		await browser.close();
		console.log( `${ passed } passed, ${ failed } failed` );
		process.exit( failed || ! passed ? 1 : 0 );
	} )();
}

const shot = async ( page, name ) => ( await page.waitForTimeout( 700 ), page.screenshot( { path: path.join( shots, name + '.png' ), fullPage: true } ) );
module.exports = { base, php, ok, axe, noSideways, signIn, run, shot, wipe };
