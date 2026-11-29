/**
 * External dependencies
 */
import classnames from 'classnames';
import { uniq } from 'lodash';

/**
 * WordPress dependencies
 */
import { __, _x } from '@wordpress/i18n';
import {
	AlignmentControl,
	BlockControls,
	InspectorControls,
	useBlockProps,
} from '@wordpress/block-editor';
import { dateI18n, getSettings as getDateSettings } from '@wordpress/date';
import {
	ExternalLink,
	PanelBody,
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useEntityProp } from '@wordpress/core-data';
import { useState } from '@wordpress/element';

const CUSTOM_FORMAT = 'custom';

export default function Edit( {
	attributes,
	setAttributes,
	context: { postId, postType },
} ) {
	const { format, showTimezone, textAlign } = attributes;
	const [ meta = {} ] = useEntityProp( 'postType', postType, 'meta', postId );
	const date = meta._wcpt_session_time * 1000; // Convert from s to ms.

	const { formats } = getDateSettings();
	const defaultFormat = formats.datetime;

	const formatOptions = uniq( [
		...Object.values( formats ),
		_x( 'D g:i A', 'short weekday name with time', 'wordcamporg' ),
		_x( 'l g:i A', 'long weekday name with time', 'wordcamporg' ),
		_x( 'M j, Y g:i A', 'medium date format with time', 'wordcamporg' ),
		_x( 'n/j/Y g:i A', 'short date format with time', 'wordcamporg' ),
	] ).map( ( formatOption ) => ( {
		value: formatOption,
		label: dateI18n( formatOption, date || new Date() ),
	} ) );

	// Last format written from Custom mode; an external change like undo no longer matches it.
	const [ customFormat, setCustomFormat ] = useState( null );
	const isCustomFormat =
		customFormat === format ||
		( !! format &&
			! formatOptions.some( ( option ) => option.value === format ) );

	const blockProps = useBlockProps( {
		className: classnames( {
			[ `has-text-align-${ textAlign }` ]: textAlign,
		} ),
	} );

	const displayFormat =
		( format || defaultFormat ) + ( showTimezone ? ' T' : '' );

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'wordcamporg' ) }>
					<SelectControl
						label={ __( 'Date Format', 'wordcamporg' ) }
						value={
							isCustomFormat
								? CUSTOM_FORMAT
								: format || defaultFormat
						}
						options={ [
							...formatOptions,
							{
								value: CUSTOM_FORMAT,
								label: __( 'Custom', 'wordcamporg' ),
							},
						] }
						onChange={ ( value ) => {
							if ( CUSTOM_FORMAT === value ) {
								setCustomFormat( format || defaultFormat );
								setAttributes( {
									format: format || defaultFormat,
								} );
								return;
							}
							setCustomFormat( null );
							setAttributes( { format: value } );
						} }
					/>
					{ isCustomFormat && (
						<TextControl
							label={ __( 'Custom format', 'wordcamporg' ) }
							value={ format || '' }
							onChange={ ( value ) => {
								setCustomFormat( value );
								setAttributes( { format: value } );
							} }
							help={
								<ExternalLink
									href={ __(
										'https://wordpress.org/documentation/article/customize-date-and-time-format/',
										'wordcamporg'
									) }
								>
									{ __(
										'Documentation on date and time formatting.',
										'wordcamporg'
									) }
								</ExternalLink>
							}
						/>
					) }
					<ToggleControl
						label={ __( 'Show Timezone', 'wordcamporg' ) }
						checked={ showTimezone }
						onChange={ () =>
							setAttributes( { showTimezone: ! showTimezone } )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<BlockControls group="block">
				<AlignmentControl
					value={ textAlign }
					onChange={ ( nextAlign ) => {
						setAttributes( { textAlign: nextAlign } );
					} }
				/>
			</BlockControls>
			<div { ...blockProps }>
				<time dateTime={ dateI18n( 'c', date ) }>
					{ dateI18n( displayFormat, date || new Date() ) }
				</time>
			</div>
		</>
	);
}
