<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( _get_cron_array() as $events ) {
	foreach ( array( 'corsivo_multilingual_rebuild_language_index', 'corsivo_multilingual_translate', 'corsivo_multilingual_expire_job', 'corsivo_multilingual_resume_jobs' ) as $hook ) {
		foreach ( $events[ $hook ] ?? array() as $event ) {
			wp_clear_scheduled_hook( $hook, $event['args'] );
		}
	}
}
