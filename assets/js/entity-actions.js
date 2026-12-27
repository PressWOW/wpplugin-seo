export default {
	'pwseo-audit': {
		isEligible( post ) {
			return post?.status === 'publish' && Boolean( post?.link );
		},
		callback( posts, { onActionPerformed } = {} ) {
			const post = posts?.[ 0 ];
			if ( ! post?.link ) {
				return;
			}

			const auditUrl = new URL( 'tools.php', window.location.href );
			auditUrl.searchParams.set( 'page', 'pwseo-audit' );
			auditUrl.searchParams.set( 'url', post.link );

			window.location.assign( auditUrl.toString() );

			if ( typeof onActionPerformed === 'function' ) {
				onActionPerformed( posts );
			}
		},
	},
};
