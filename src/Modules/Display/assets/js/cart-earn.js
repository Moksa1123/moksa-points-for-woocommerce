/* global wc, wp */
( function () {
	'use strict';

	var OrderMeta = window.wc && window.wc.blocksCheckout && window.wc.blocksCheckout.ExperimentalOrderMeta;
	if ( ! OrderMeta || ! window.wp || ! window.wp.plugins || ! window.wp.element ) {
		return;
	}
	var el = window.wp.element.createElement;

	/** One line under the totals. The text is finished and filtered (wp_kses_post) on the server. */
	function Hint( props ) {
		var data = props.extensions && props.extensions[ 'moksafopoi-earn' ];
		if ( ! data || ! data.html ) {
			return null;
		}
		return el(
			'div',
			{ className: 'wc-block-components-totals-wrapper moksafopoi-disp-cart-block' },
			el(
				'div',
				{ className: 'wc-block-components-totals-item' },
				el( 'span', { className: 'wc-block-components-totals-item__label' }, data.label ),
				el( 'span', { className: 'wc-block-components-totals-item__value', dangerouslySetInnerHTML: { __html: data.html } } )
			)
		);
	}

	window.wp.plugins.registerPlugin( 'moksafopoi-cart-earn', {
		scope: 'woocommerce-checkout',
		render: function () {
			return el( OrderMeta, null, el( Hint ) );
		},
	} );
}() );
