/**
 * Gives jsdom the text encoding Node has, for modules that need it as they load.
 *
 * `@wordpress/core-data` loads `@wordpress/sync`, which builds a `TextEncoder` at import
 * time. Imported before it, this runs first.
 */

import { TextDecoder, TextEncoder } from 'util';

Object.assign( global, { TextDecoder, TextEncoder } );
