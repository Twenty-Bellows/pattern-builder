/**
 * Which console errors are the page's, and which are the test runner's own.
 */

/**
 * Chromium's report of a script it would not run in a tile's frame.
 */
const BLOCKED_IN_A_TILE =
	/^Blocked script execution in '[^']*[?&]pattern_builder_tile=[^']*' because the document's frame is sandboxed and the 'allow-scripts' permission is not set\./;

/**
 * Whether a console error was caused by Playwright recording a trace rather
 * than by the page. A trace with snapshots evaluates a script in every frame
 * at each action, and a pattern's tile is a sandboxed frame that runs none, so
 * Chromium reports each attempt as an error of that frame. It happens only
 * while a trace is recorded, which is every run of the pull request workflow.
 *
 * A tile that carried a script of its own would raise the same words, so that
 * is held by its own test, on the documents themselves: "a tile carries
 * nothing a browser would run" in `specs/browse-screen.spec.js`.
 *
 * @param {string} text The console message.
 * @return {boolean} Whether to leave it out of a test's errors.
 */
function isTraceSnapshotNoise( text ) {
	return BLOCKED_IN_A_TILE.test( text );
}

module.exports = { isTraceSnapshotNoise };
