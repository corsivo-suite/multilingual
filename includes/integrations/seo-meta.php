<?php

namespace Corsivo\Multilingual;

defined( 'ABSPATH' ) || exit;

function register_seo_meta_hooks(): void {
	add_filter( 'corsivo_multilingual_post_meta_policies', __NAMESPACE__ . '\\seo_translation_meta_policies' );
}

function seo_translation_meta_policies( array $policies ): array {
	foreach ( array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_opengraph-title', '_yoast_wpseo_opengraph-description', '_yoast_wpseo_twitter-title', '_yoast_wpseo_twitter-description', 'rank_math_title', 'rank_math_description', 'rank_math_facebook_title', 'rank_math_facebook_description', 'rank_math_twitter_title', 'rank_math_twitter_description', '_corsivo_seo_title', '_corsivo_seo_description' ) as $key ) {
		$policies[ $key ] = 'translate';
	}
	foreach ( array( '_yoast_wpseo_opengraph-image-id', '_yoast_wpseo_opengraph-image', '_yoast_wpseo_twitter-image-id', '_yoast_wpseo_twitter-image', '_yoast_wpseo_meta-robots-noindex', '_yoast_wpseo_meta-robots-nofollow', 'rank_math_robots', 'rank_math_facebook_image', 'rank_math_facebook_image_id', '_corsivo_seo_social_image', '_corsivo_seo_noindex' ) as $key ) {
		$policies[ $key ] = 'copy';
	}
	return $policies;
}
