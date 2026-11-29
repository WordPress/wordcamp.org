/**
 * External dependencies
 */
import renderer, { act } from 'react-test-renderer';

/**
 * Internal dependencies
 */
import Edit from '../edit';

jest.mock( '@wordpress/block-editor', () => ( {
	AlignmentControl: () => null,
	BlockControls: () => null,
	InspectorControls: ( { children } ) => children,
	useBlockProps: () => ( {} ),
} ) );

jest.mock( '@wordpress/components', () => ( {
	ExternalLink: () => null,
	PanelBody: ( { children } ) => children,
	SelectControl: () => null,
	TextControl: () => null,
	ToggleControl: () => null,
} ) );

jest.mock( '@wordpress/core-data', () => ( {
	useEntityProp: () => [ { _wcpt_session_time: 1700000000 } ],
} ) );

const { SelectControl, TextControl } = jest.requireMock(
	'@wordpress/components'
);

function renderEdit( attributes, setAttributes = () => {} ) {
	let component;
	act( () => {
		component = renderer.create(
			<Edit
				attributes={ { showTimezone: false, ...attributes } }
				setAttributes={ setAttributes }
				context={ { postId: 1, postType: 'wcb_session' } }
			/>
		);
	} );
	return component;
}

describe( 'Session Date edit', () => {
	test( 'offers a custom format option.', () => {
		const component = renderEdit( {} );
		const select = component.root.findByType( SelectControl );

		expect( select.props.options ).toContainEqual(
			expect.objectContaining( { value: 'custom' } )
		);
		expect( component.root.findAllByType( TextControl ) ).toHaveLength( 0 );
	} );

	test( 'shows the custom format field for a format not in the list.', () => {
		const component = renderEdit( { format: 'Y-m-d \\a\\t H:i' } );

		expect( component.root.findByType( SelectControl ).props.value ).toBe(
			'custom'
		);
		expect( component.root.findByType( TextControl ).props.value ).toBe(
			'Y-m-d \\a\\t H:i'
		);
		expect( component.root.findByType( 'time' ).children ).toEqual( [
			'2023-11-14 at 22:13',
		] );
	} );

	test( 'saves the typed format.', () => {
		const setAttributes = jest.fn();
		const component = renderEdit( {}, setAttributes );

		act( () => {
			component.root
				.findByType( SelectControl )
				.props.onChange( 'custom' );
		} );
		act( () => {
			component.root.findByType( TextControl ).props.onChange( 'D, H:i' );
		} );

		expect( setAttributes ).toHaveBeenLastCalledWith( {
			format: 'D, H:i',
		} );
	} );
} );
