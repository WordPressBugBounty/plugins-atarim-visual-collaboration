<?php
/**
 * Detects Avada (theme) and its Fusion settings layer.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Avada_Detector {

    public function __construct() {}

    /**
     * Avada is available when its Fusion settings class is present. We key on
     * Fusion_Settings (the theme-options store) rather than the theme name, so
     * this works regardless of child-theme naming.
     */
    public function avcf_avada_is_available() {
        return class_exists( 'Fusion_Settings' );
    }

    public function avcf_avada_version() {
        return defined( 'AVADA_VERSION' ) ? AVADA_VERSION : '';
    }
}
