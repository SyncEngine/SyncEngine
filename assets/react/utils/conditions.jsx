import { useTranslator } from '../hooks/useTranslator.js';
import { isTag, parseTag } from './tags';
import { deepEqual } from './data';

export const OPERATOR_SET                 = 'set'; //'?';
export const OPERATOR_NOT_SET             = 'not_set'; //'!?';
export const OPERATOR_EMPTY               = 'empty'; //'!';
export const OPERATOR_NOT_EMPTY           = 'not_empty'; //'!!';
export const OPERATOR_IN                  = 'in'; //'@'; // '∈'
export const OPERATOR_NOT_IN              = 'not_in'; //'!@'; // '∉'
export const OPERATOR_IN_STRICT           = 'in_strict'; //'@='; // '∈='
export const OPERATOR_NOT_IN_STRICT       = 'not_in_strict'; //'!@='; // '∉='
export const OPERATOR_CONTAINS            = 'contains'; //':'; // '∋'
export const OPERATOR_NOT_CONTAINS        = 'not_contains'; //'!:'; // '∌'
export const OPERATOR_CONTAINS_STRICT     = 'contains_strict'; //':='; // '∋='
export const OPERATOR_NOT_CONTAINS_STRICT = 'not_contains_strict'; //'!:='; // '∌='
export const OPERATOR_HAS_KEY             = 'has_key'; //'#';
export const OPERATOR_NOT_HAS_KEY         = 'not_has_key'; //'!#';
export const OPERATOR_LESSER              = '<';
export const OPERATOR_GREATER             = '>';
export const OPERATOR_LESSER_OR_EQUAL     = '<=';
export const OPERATOR_GREATER_OR_EQUAL    = '>=';
export const OPERATOR_EQUAL               = '==';
export const OPERATOR_NOT_EQUAL           = '!=';
export const OPERATOR_EQUAL_STRICT        = '===';
export const OPERATOR_NOT_EQUAL_STRICT    = '!==';
export const OPERATOR_STARTS_WITH         = 'starts_with'; //'^';
export const OPERATOR_NOT_STARTS_WITH     = 'not_starts_with'; //'!^';
export const OPERATOR_ENDS_WITH           = 'ends_with'; //'$';
export const OPERATOR_NOT_ENDS_WITH       = 'not_ends_with'; //'!$';
export const OPERATOR_REGEX               = 'regex';

const OPERATORS = {};

function getOperators() {
	const { t } = useTranslator();

	if ( ! isEmpty( OPERATORS ) ) {
		return OPERATORS;
	}

	OPERATORS[ OPERATOR_EQUAL_STRICT ] = '===';
	OPERATORS[ OPERATOR_NOT_EQUAL_STRICT ] = '!==';
	OPERATORS[ OPERATOR_EQUAL ] = '==';
	OPERATORS[ OPERATOR_NOT_EQUAL ] = '!=';
	OPERATORS[ OPERATOR_GREATER_OR_EQUAL ] = '>=';
	OPERATORS[ OPERATOR_LESSER_OR_EQUAL ] = '<=';
	OPERATORS[ OPERATOR_GREATER ] = '>';
	OPERATORS[ OPERATOR_LESSER ] = '<';
	OPERATORS[ OPERATOR_IN ] = t('in');
	OPERATORS[ OPERATOR_NOT_IN ] = t('not in');
	OPERATORS[ OPERATOR_IN_STRICT ] = t('in (strict)');
	OPERATORS[ OPERATOR_NOT_IN_STRICT ] = t('not in (strict)');
	OPERATORS[ OPERATOR_CONTAINS ] = t('contains');
	OPERATORS[ OPERATOR_NOT_CONTAINS ] = t('not contains');
	OPERATORS[ OPERATOR_CONTAINS_STRICT ] = t('contains (strict)');
	OPERATORS[ OPERATOR_NOT_CONTAINS_STRICT ] = t('not contains (strict)');
	OPERATORS[ OPERATOR_HAS_KEY ] = t('has key');
	OPERATORS[ OPERATOR_NOT_HAS_KEY ] = t('not has key');
	OPERATORS[ OPERATOR_SET ] = t('is set');
	OPERATORS[ OPERATOR_NOT_SET ] = t('not set');
	OPERATORS[ OPERATOR_EMPTY ] = t('is empty');
	OPERATORS[ OPERATOR_NOT_EMPTY ] = t('not empty');
	OPERATORS[ OPERATOR_REGEX ] = t( 'regex' );
	OPERATORS[ OPERATOR_STARTS_WITH ] = t('starts with');
	OPERATORS[ OPERATOR_NOT_STARTS_WITH ] = t('not starts with');
	OPERATORS[ OPERATOR_ENDS_WITH ] = t('ends with');
	OPERATORS[ OPERATOR_NOT_ENDS_WITH ] = t('not ends with');

	return OPERATORS;
}

function getOperator( operator ) {
	switch( operator ) {
		case '?': case 'isset': case 'defined': return OPERATOR_SET;
		case '!?': case 'notset': case 'undefined': return OPERATOR_NOT_SET;
		case '!': return OPERATOR_EMPTY;
		case '!!': case 'notempty': return OPERATOR_NOT_EMPTY;
		case '@': case 'in': return OPERATOR_IN;
		case '!@': case 'not_in': return OPERATOR_NOT_IN;
		case '@=': case 'in_strict': return OPERATOR_IN_STRICT;
		case '!@=': case 'not_in_strict': return OPERATOR_NOT_IN_STRICT;
		case ':': case 'contains': return OPERATOR_CONTAINS;
		case '!:': case 'not_contains': return OPERATOR_NOT_CONTAINS;
		case ':=': case 'contains_strict': return OPERATOR_CONTAINS_STRICT;
		case '!:=': case 'not_contains_strict': return OPERATOR_NOT_CONTAINS_STRICT;
		case '#': case 'haskey': return OPERATOR_HAS_KEY;
		case '!#': case 'nothaskey': return OPERATOR_NOT_HAS_KEY;
		case 'lt': case 'lesser': return OPERATOR_LESSER;
		case 'gt': case 'greater': return OPERATOR_GREATER;
		case 'le': case 'lesser_or_equal': return OPERATOR_LESSER_OR_EQUAL;
		case 'ge': case 'greater_or_equal': return OPERATOR_GREATER_OR_EQUAL;
		case 'eq': case 'equal': return OPERATOR_EQUAL;
		case 'ne': case 'not_equal': return OPERATOR_NOT_EQUAL;
		case 'eqs': case 'equal_strict': return OPERATOR_EQUAL_STRICT;
		case 'nes': case 'not_equal_strict': return OPERATOR_NOT_EQUAL_STRICT;
		case '^': case 'starts_with': return OPERATOR_STARTS_WITH;
		case '!^': case 'not_starts_with': return OPERATOR_NOT_STARTS_WITH;
		case '$': case 'ends_with': return OPERATOR_ENDS_WITH;
		case '!$': case 'not_ends_with': return OPERATOR_NOT_ENDS_WITH;
		case '.*': return OPERATOR_REGEX;
		default: return operator;
	}
}

function validate( conditions, resource, operator = 'AND' ) {
	let any = 'OR' === ( operator || '' ).toUpperCase() || '||' === ( operator || '' );

	if ( ! conditions || ! Object.keys( conditions ).length ) {
		return true;
	}

	if ( Array.isArray( conditions ) ) {
		return validateList( conditions, resource, operator );
	}

	if ( conditions.hasOwnProperty( 'conditions' ) ) {
		conditions.operator ??= operator;
		return validateRow( conditions, resource );
	}

	let parsedConditions = Object.entries( conditions ).map( ( [ key, condition ] ) => {
		let compare = condition;
		let condOperator = null;
		if ( 'object' === typeof condition && condition !== null && ( condition.hasOwnProperty( 'compare' ) || condition.hasOwnProperty( 'operator' ) ) ) {
			compare = condition.compare !== undefined ? condition.compare : null;
			condOperator = condition.operator !== undefined ? condition.operator : null;
			key = condition.key !== undefined ? condition.key : key;
		}
		return { key, compare, operator: condOperator };
	} );

	let valid = false;

	for ( let i = 0; i < parsedConditions.length; i++ ) {
		const condition = parsedConditions[ i ];
		if ( ! condition ) {
			continue;
		}

		valid = validateRow( condition, resource );

		if ( ! valid && ! any ) {
			return false;
		}
		if ( valid && any ) {
			return true;
		}
	}

	return valid;
}

function validateList( conditions, resource, operator = 'AND' ) {
	let any = 'OR' === ( operator || '' ).toUpperCase() || '||' === ( operator || '' );
	let valid = false;

	for ( let i = 0; i < conditions.length; i++ ) {
		const condition = conditions[ i ];
		if ( ! condition ) {
			continue;
		}

		valid = validateRow( condition, resource );

		if ( ! valid && ! any ) {
			return false;
		}
		if ( valid && any ) {
			return true;
		}
	}

	return valid;
}

function validateRow( row, data ) {
	if ( row.hasOwnProperty( 'conditions' ) ) {
		if ( ! row.conditions || ! Object.keys( row.conditions ).length ) {
			return true;
		}
		return validate( row.conditions, data, row.operator ?? 'AND' );
	}

	return validateCondition( row, data );
}

function validateCondition( condition, data ) {
	if ( condition.hasOwnProperty( 'source' ) && ( ! isEmpty( condition.source ) || ! isScalar( condition.source ) ) ) {
		data = condition.source;
	}

	let key = condition.key !== undefined ? condition.key : '';
	if ( isEmpty( key ) ) {
		if ( isEmpty( condition.operator ) ) {
			return true;
		}
		data = { data: data };
		key = 'data';
	} else if ( ! isKey( key ) ) {
		data = { data: key };
		key = 'data';
	} else if ( isTag( key, false ) && data && 'object' === typeof data && ! data.hasOwnProperty( key ) ) {
		// Resolve nested (dot notation) keys.
		data = { [ key ]: parseTag( key, data ) };
	}

	let compare = condition.compare !== undefined ? condition.compare : null;
	let operator = condition.operator !== undefined ? getOperator( condition.operator ) : null;

	if ( ! operator ) {
		if ( false === compare ) {
			operator = OPERATOR_EMPTY;
		} else if ( true === compare ) {
			operator = OPERATOR_NOT_EMPTY;
		} else {
			operator = ( 'object' === typeof compare ) ? OPERATOR_IN : 'default';
		}
	}

	let valid = true;

	switch ( operator ) {
		case OPERATOR_SET:
			valid = data.hasOwnProperty( key );
			break;
		case OPERATOR_NOT_SET:
			valid = ! data.hasOwnProperty( key );
			break;
		case OPERATOR_EMPTY:
			valid = ! data.hasOwnProperty( key ) || isEmpty( data[ key ] );
			break;
		case OPERATOR_NOT_EMPTY:
			valid = data.hasOwnProperty( key ) && ! isEmpty( data[ key ] );
			break;
		case OPERATOR_IN:
		case OPERATOR_IN_STRICT:
			valid = data.hasOwnProperty( key ) && hasValue( compare, data[ key ] );
			break;
		case OPERATOR_NOT_IN:
		case OPERATOR_NOT_IN_STRICT:
			valid = ! data.hasOwnProperty( key ) || ! hasValue( compare, data[ key ] );
			break;
		case OPERATOR_CONTAINS:
		case OPERATOR_CONTAINS_STRICT:
			valid = data.hasOwnProperty( key ) && hasValue( data[ key ], compare );
			break;
		case OPERATOR_NOT_CONTAINS:
		case OPERATOR_NOT_CONTAINS_STRICT:
			valid = ! data.hasOwnProperty( key ) || ! hasValue( data[ key ], compare );
			break;
		case OPERATOR_HAS_KEY:
			valid = data.hasOwnProperty( key ) && data[ key ].hasOwnProperty( compare );
			break;
		case OPERATOR_NOT_HAS_KEY:
			valid = ! data.hasOwnProperty( key ) || ! data[ key ].hasOwnProperty( compare );
			break;
		case OPERATOR_STARTS_WITH:
			valid = data.hasOwnProperty( key ) && startsWith( data[ key ], compare );
			break;
		case OPERATOR_NOT_STARTS_WITH:
			valid = data.hasOwnProperty( key ) && ! startsWith( data[ key ], compare );
			break;
		case OPERATOR_ENDS_WITH:
			valid = data.hasOwnProperty( key ) && endsWith( data[ key ], compare );
			break;
		case OPERATOR_NOT_ENDS_WITH:
			valid = data.hasOwnProperty( key ) && ! endsWith( data[ key ], compare );
			break;
		case OPERATOR_REGEX:
			valid = data.hasOwnProperty( key ) && isMatch( data[ key ], compare );
			break;
		case OPERATOR_LESSER:
			valid = data[ key ] < compare;
			break;
		case OPERATOR_GREATER:
			valid = data[ key ] > compare;
			break;
		case OPERATOR_LESSER_OR_EQUAL:
			valid = data[ key ] <= compare;
			break;
		case OPERATOR_GREATER_OR_EQUAL:
			valid = data[ key ] >= compare;
			break;
		case OPERATOR_NOT_EQUAL:
			valid = data[ key ] != compare;
			break;
		case OPERATOR_EQUAL:
			valid = data[ key ] == compare;
			break;
		case OPERATOR_NOT_EQUAL_STRICT:
			valid = data[ key ] !== compare;
			break;
		case OPERATOR_EQUAL_STRICT:
		default:
			valid = data[ key ] === compare;
			break;
	}

	return valid;
}

/**
 * Wrapper for hasOwnProperty to validate the object and key.
 * @param {array|object} obj
 * @param {*} key
 * @return {*}
 */
function hasKey( obj, key ) {
	if ( isEmpty( obj ) ) {
		return false;
	}
	if ( 'object' !== typeof obj ) {
		return false;
	}
	// Also works on arrays.
	return obj.hasOwnProperty( key );
}

/**
 * Check if an object or array contains a value.
 * @param {array} obj
 * @param {*} value
 * @return {*}
 */
function hasValue( obj, value ) {
	if ( isScalar( obj ) || isEmpty( obj ) ) {
		return false;
	}
	return obj.includes( value );
}

/**
 * Same as hasValue but if value is an object|array it will check if -any- value matches.
 * @param {array} obj
 * @param {*} value
 * @return {*}
 */
function hasOneOfValue( obj, value ) {
	if ( isScalar( obj ) || isEmpty( obj ) ) {
		return false;
	}
	if ( null !== value && 'object' === typeof value ) {
		if ( isArray( value ) ) {
			return value.some( ( val ) => obj.includes( val ) );
		}
		return Object.values( value ).some( ( val ) => obj.includes( val ) );
	}
	return obj.includes( value );
}

/**
 * If subject is an object|array it will check if the first value matches.
 * @param {string|object} subject
 * @param {*} compare
 * @param {boolean} strict
 * @return {boolean}
 */
function startsWith( subject, compare, strict ) {
	if ( isString( subject ) ) {
		return subject.startsWith( compare );
	}
	if ( 'object' === typeof subject ) {
		if ( strict ) {
			return compare === [ ...subject ].shift();
		}
		return compare == [ ...subject ].shift();
	}
	return false;
}

/**
 * If subject is an object|array it will check if the last value matches.
 * @param {string|object} subject
 * @param {*} compare
 * @param {boolean} strict
 * @return {boolean}
 */
function endsWith( subject, compare, strict ) {
	if ( isString( subject ) ) {
		return subject.endsWith( compare );
	}
	if ( 'object' === typeof subject ) {
		if ( strict ) {
			return compare === [ ...subject ].pop();
		}
		return compare == [ ...subject ].pop();
	}
	return false;
}

/**
 * Checks the value contents and compares it to a set of default values.
 * Empty values like empty object keys are not considered configured.
 * Set values that are the same as the default values are also not considered configured.
 *
 * @param {*} value
 * @param {*} compare
 * @return {boolean}
 */
function isConfigured( value, compare = null ) {
	if ( 'object' !== typeof value ) {
		if ( isSet( value ) && isSet( compare ) ) {
			return ! isEqual( value, compare );
		}
		return ! isEmptyConfigValue( value );
	}

	if ( Array.isArray( value ) ) {
		if ( ! Array.isArray( compare ) ) {
			compare = [];
		}

		for ( const index in value.filter(isSet) ) {
			if ( isConfigured( value[ index ], compare[ compare.indexOf( value[ index ] ) ] ) ) {
				return true;
			}
		}
		return false;
	}

	if ( ! isObject( compare ) ) {
		compare = {};
	}

	for ( const key in value ) {
		if ( ! value.hasOwnProperty( key ) ) { continue; }
		if ( isConfigured( value[ key ], compare[ key ] ) ) {
			return true;
		}
	}
	return false;
}

function isEmptyConfigValue( value ) {
	switch ( typeof value ) {
		case 'string':
			return '' === value;
		case 'boolean':
		case 'number':
		case 'bigint':
			return false;
		case 'object':
			if ( null === value ) {
				return true;
			} else if ( Array.isArray( value ) ) {
				return value.every( isEmptyConfigValue );
			}
			return Object.values( value ).every( isEmptyConfigValue );
		case 'function':
		case 'symbol':
		case 'undefined':
		default:
			return true;
	}
}

function isEmpty( value ) {
	switch ( typeof value ) {
		case 'string':
		case 'boolean':
			return ! value;
		case 'number':
			return 0 === value;
		case 'bigint':
			return 0n === value;
		case 'object':
			if ( null === value ) {
				return true;
			} else if ( Array.isArray( value ) ) {
				return 0 === value.length;
			} else {
				return 0 === Object.keys( value ).length;
			}
		case 'function':
		case 'symbol':
			return false;
		case 'undefined':
		default:
			return true;
	}
}

/**
 * Check for a set variable or function.
 * @param value
 * @return {boolean}
 */
function isSet( value ) {
	return null !== value && 'undefined' !== typeof value;
}

/**
 * Check for a set value.
 * Functions and symbols are not values.
 * @param value
 * @return {boolean}
 */
function isValue( value ) {
	switch ( typeof value ) {
		case 'string':
		case 'boolean':
		case 'number':
		case 'bigint':
		case 'object':
			return ( null !== value );
		case 'symbol':
		case 'function':
		case 'undefined':
		default:
			return false;
	}
}

function isScalar( value ) {
	return /boolean|number|bigint|string/.test( typeof value );
}

function isPrimitive( value ) {
	if ( null === value ) {
		return true;
	}
	return /boolean|number|bigint|string|undefined|symbol/.test( typeof value );
}

function isFunction( value ) {
	return 'function' === typeof value;
}

function isEvent( value ) {
	if ( ! value || typeof value !== 'object' ) return false;
	// In most environments this will be true for all Event types
	if ( typeof Event !== 'undefined' && value instanceof Event ) return true;
	// DOM/React event: has target and preventDefault
	if ( 'target' in value && typeof value.preventDefault === 'function' ) return true;
	// jQuery event: has originalEvent
	if ( 'originalEvent' in value && typeof value.originalEvent === 'object' ) return true;
	// Fallback
	return typeof value.type === 'string' &&
	       typeof value.bubbles === 'boolean' &&
	       typeof value.cancelable === 'boolean' &&
	       typeof value.preventDefault === 'function' &&
	       typeof value.stopPropagation === 'function';
}

function isKey( value ) {
	switch ( typeof value ) {
		case 'string':
			return ! isEmpty( value )
		case 'number':
		case 'bigint':
			return true;
		case 'boolean':
		case 'object':
		case 'function':
		case 'symbol':
		case 'undefined':
		default:
			return false;
	}
}

function isFalse( value, strict = false, parseString = true ) {
	if ( strict ) {
		switch ( value ) {
			case false:
			case 0:
				return true;
		}
		return false;
	}
	if ( isString( value ) && parseString ) {
		switch ( value.trim().toLowerCase() ) {
			case 'false':
			case '0':
			case 'off':
			case 'no':
				return true;
		}
	}
	return isEmpty( value );
}

function isTrue( value, strict = false, parseString = true ){
	if ( strict ) {
		switch ( value ) {
			case true:
			case 1:
				return true;
		}
		return false;
	}
	if ( isString( value ) && parseString ) {
		switch ( value.trim().toLowerCase() ) {
			case 'true':
			case '1':
			case 'on':
			case 'yes':
				return true;
		}
	}
	return ! isFalse( value, strict, parseString );
}

function isId( value ) {
	return 0 < value && /^\d+$/.test( value );
}

/**
 * @link https://stackoverflow.com/a/21696585
 * @param {object} element
 * @returns {boolean}
 */
function isElementHidden( element ) {
	return ( element.offsetParent === null );
}

function isIterable( variable ) {
	return 'object' === typeof variable && null !== variable;
}

function isObject( variable ) {
	return 'object' === typeof variable && ! Array.isArray( variable ) && null !== variable;
}

function isPromise( variable ) {
	return variable instanceof Promise;
}

function isArray( variable ) {
	return Array.isArray( variable );
}

function isBool( variable ) {
	return 'boolean' === typeof variable;
}

function isString( variable ) {
	return 'string' === typeof variable;
}

function isNumeric( value ) {
	if ( typeof value === 'number' ) {
		return true;
	}
	if ( typeof value !== 'string' ) {
		return false;
	}
	return ! isNaN( value ) && ! isNaN( parseFloat( value ) );
}

function isMatch( string, regex ) {
	if ( ! isString( string ) || ! isString( regex ) ) {
		return false;
	}
	if ( ! regex.startsWith( '/' ) ) {
		return string.match( regex ) !== null;
	}
	// Regex with flags.
	const parts = /\/(.*)\/(.*)/.exec( regex );
	return string.match( new RegExp( parts[1], parts[2] ) ) !== null;
}

function isEqual( a, b ) {
	if ( 'object' === typeof a && 'object' === typeof b ) {
		return deepEqual( a, b );
	}

	return a === b;
}

/**
 * @param {string} value
 * @return {boolean}
 */
function isMultiline( value ) {
	return 'string' === typeof value && -1 !== value.indexOf( "\n" );
}

/**
 * @param {string} value
 * @returns {boolean}
 */
function isUrl( value ) {
	if ( ! isString( value ) || isEmpty( value ) ) {
		return false;
	}
	try {
		const url = new URL( value );
		return true;
	} catch ( _ ) {
		return false;
	}
}

function isFieldEditable( props ) {
	// Only on false, not on undefined/empty.
	if ( false === props.editable ) {
		return false;
	}
	return ! props.disabled && ! props.readonly && ! props.readOnly;
}

function isItemDisabled( item ) {
	return ( item.disabled || item._disabled || 'disabled' === item.status )
}

export {
	getOperators,
	validate,
	hasKey,
	hasValue,
	startsWith,
	endsWith,
	isConfigured,
	isEmptyConfigValue,
	isEmpty,
	isSet,
	isValue,
	isScalar,
	isFunction,
	isPrimitive,
	isEvent,
	isKey,
	isFalse,
	isTrue,
	isId,
	isElementHidden,
	isIterable,
	isObject,
	isPromise,
	isArray,
	isBool,
	isString,
	isNumeric,
	isMatch,
	isEqual,
	isMultiline,
	isUrl,
	isFieldEditable,
	isItemDisabled,
}
