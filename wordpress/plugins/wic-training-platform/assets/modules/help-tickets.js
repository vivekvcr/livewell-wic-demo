/*
 * Report a problem: add the screen size and language to the browser details the server
 * already filled in, so administrators can reproduce layout problems.
 */
( function () {
	var f = document.querySelector( '[data-wic-help-browser]' );
	if ( f && window.screen ) {
		f.value = f.value + ' | screen ' + window.screen.width + 'x' + window.screen.height + ' | window ' + window.innerWidth + 'x' + window.innerHeight + ' | ' + ( navigator.language || '' );
	}
}() );
