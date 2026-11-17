<?php
/**
 * FluentCRM detector.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined('ABSPATH') ) {
    exit;
}

class AVCF_FluentCRM_Detector {

    public function avcf_fluentcrm_is_available() {
        return defined( 'FLUENTCRM' ) && class_exists( '\FluentCrm\App\Models\Subscriber' );
    }
}
