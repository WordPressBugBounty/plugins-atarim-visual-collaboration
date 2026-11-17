<?php
/**
 * Detects Wordfence Security.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Wordfence_Detector {

    public function __construct() {}

    public function avcf_wordfence_is_available() {
        return defined( 'WORDFENCE_VERSION' ) && class_exists( 'wfConfig' );
    }

    public function avcf_wordfence_version() {
        return defined( 'WORDFENCE_VERSION' ) ? WORDFENCE_VERSION : '';
    }
}
