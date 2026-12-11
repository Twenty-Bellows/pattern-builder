/**
 * The person's word that a save may take a name away from the places that fill it.
 *
 * The server refuses to store a theme pattern whose change turns off or renames overrides
 * other places fill, whoever asks and by whatever path, unless the request says the person
 * was shown those places. The editor's question gives that word and the request that
 * follows takes it: it is good for one request, and for no longer than a save takes to be
 * sent.
 */

let confirmed = false;

/**
 * Records that the person agreed to the save about to be sent.
 *
 * @return {void}
 */
export function confirmOverridesOnce() {
	confirmed = true;
	setTimeout( () => {
		confirmed = false;
	}, 2000 );
}

/**
 * Takes the person's agreement for the request about to be sent, if they gave it.
 *
 * @return {boolean} Whether the request may say the change was confirmed.
 */
export function takeOverrideConfirmation() {
	const was = confirmed;

	confirmed = false;

	return was;
}

/**
 * Whether the person has already agreed to the save about to be sent, so that it is not
 * asked about a second time on its way out.
 *
 * @return {boolean} Whether the agreement is waiting to be taken.
 */
export function hasOverrideConfirmation() {
	return confirmed;
}
