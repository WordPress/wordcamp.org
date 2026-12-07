import { act, create } from 'react-test-renderer';
import ResourcesField from '../src/components/event-form/resources-field';
import { EMPTY_RESOURCES, normalizeResources } from '../src/components/event-form/resources';

jest.mock( '@wordpress/components', () => ( {
	TextControl: 'text-control',
	TextareaControl: 'textarea-control',
} ) );

describe( 'normalizeResources', () => {
	test( 'keeps the four fields as strings', () => {
		const resources = {
			album: 'https://photos.example.org/1',
			recording: 'https://wordpress.tv/talk/',
			slides: 'https://slides.example.org/deck',
			recap: 'Thirty came.\nNext: blocks.',
		};

		expect( normalizeResources( resources ) ).toEqual( resources );
	} );

	test( 'fills in missing fields and drops unknown or non-string ones', () => {
		expect( normalizeResources( { album: 'https://photos.example.org/1', recap: 42, extra: 'x' } ) ).toEqual( {
			album: 'https://photos.example.org/1',
			recording: '',
			slides: '',
			recap: '',
		} );
	} );

	test( 'treats an unset value as empty', () => {
		expect( normalizeResources( undefined ) ).toEqual( EMPTY_RESOURCES );
		expect( normalizeResources( null ) ).toEqual( EMPTY_RESOURCES );
		expect( normalizeResources( 'https://example.org' ) ).toEqual( EMPTY_RESOURCES );
	} );
} );

describe( 'ResourcesField', () => {
	const render = ( value ) => {
		let field;
		act( () => {
			field = create( <ResourcesField value={ value } onChange={ () => {} } classPrefix="test" isSeriesDate /> );
		} );
		return field.root;
	};

	test( 'has the fields on a date that has ended', () => {
		const root = render( EMPTY_RESOURCES );

		expect( root.findAllByType( 'text-control' ) ).toHaveLength( 3 );
		expect( root.findAllByType( 'textarea-control' ) ).toHaveLength( 1 );
	} );

	test( 'says where to add them, without the fields, on a date to come', () => {
		const root = render( null );

		expect( root.findAllByType( 'text-control' ) ).toHaveLength( 0 );
		expect( root.findByType( 'p' ).children.join( '' ) ).toContain( 'once it has ended' );
	} );
} );
