export default {
	'pwseo-audit': {
		isEligible: ( post ) =>
			post?.status === 'publish' && Boolean( post?.link ),
		callback( posts, { onActionPerformed } = {} ) {
			const link = posts?.[ 0 ]?.link;
			if ( ! link ) {
				return;
			}
			const url = new URL( 'tools.php', window.location.href );
			url.searchParams.set( 'page', 'pwseo-audit' );
			url.searchParams.set( 'url', link );
			window.location.assign( url.toString() );
			onActionPerformed?.( posts );
		},
	},
};
