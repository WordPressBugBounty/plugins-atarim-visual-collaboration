<?php
/**
 * MailPoet detector.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined('ABSPATH') ) {
    exit;
}

class AVCF_MailPoet_Detector {

    public function avcf_mailpoet_is_available() {
        return defined( 'MAILPOET_VERSION' ) && class_exists( '\MailPoet\API\API' ) && class_exists( '\MailPoet\DI\ContainerWrapper' );
    }
}
