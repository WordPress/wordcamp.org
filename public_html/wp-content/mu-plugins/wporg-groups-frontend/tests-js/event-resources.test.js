import { EMPTY_RESOURCES, normalizeResources } from '../src/components/event-form/resources';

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
