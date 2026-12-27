<?php
/**
 * Feed request classifier.
 *
 * @package PressWOW\SEO
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\Feeds;

/**
 * Maps immutable request facts to feed-family identifiers.
 */
final class Feed_Request_Classifier {

	/**
	 * Return the applicable family identifiers for a request.
	 *
	 * @return array<int, string>
	 */
	public function classify( Feed_Request_Context $context ): array {
		if ( ! $context->is_feed ) {
			return array();
		}

		if ( $context->is_legacy_comments ) {
			return array( 'global_comments' );
		}

		if ( $context->is_comment_feed && $context->is_singular ) {
			return array( 'post_comments' );
		}

		$identifiers = $context->is_comment_feed ? array( 'global_comments' ) : array();
		$this->append_contextual_identifiers( $identifiers, $context );

		return array() === $identifiers ? array( 'general' ) : $identifiers;
	}

	/**
	 * @param array<int, string> $identifiers Identifiers to extend.
	 */
	private function append_contextual_identifiers( array &$identifiers, Feed_Request_Context $context ): void {
		if ( null !== $context->taxonomy ) {
			$this->append_if_storable( $identifiers, Feed_Family_Registry::taxonomy_identifier( $context->taxonomy ) );
		}

		if ( null !== $context->post_type ) {
			$this->append_if_storable( $identifiers, Feed_Family_Registry::post_type_identifier( $context->post_type ) );
		}

		if ( $context->is_author ) {
			$identifiers[] = 'author';
		}

		if ( $context->is_search ) {
			$identifiers[] = 'search';
		}

		if ( $context->is_date ) {
			$identifiers[] = 'date';
		}
	}

	/**
	 * @param array<int, string> $identifiers Identifiers to extend.
	 */
	private function append_if_storable( array &$identifiers, string $identifier ): void {
		if ( Feed_Family_Registry::is_storable_identifier( $identifier ) && ! in_array( $identifier, $identifiers, true ) ) {
			$identifiers[] = $identifier;
		}
	}
}
