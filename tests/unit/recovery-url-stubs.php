<?php
/**
 * The FluentCRM and EDD pieces EddCartDriver::getRecoveryUrl() needs, for RecoveryUrlTest.
 * Loaded only in that test's own processes.
 */

namespace FluentCrm\App\Modules\AbandonCart\Drivers {
	abstract class AbstractCartDriver {
		public function getHandlerName() {
			return 'fc_cart_' . $this->getProviderSlug();
		}
	}
}

namespace FluentCrm\App\Modules\AbandonCart {
	class AbandonCartModel {
		public $status;
		public $checkout_key = 'abc123';
	}
}

namespace {
	define( 'FLUENTCRM_EXTERNAL_URL_PARAM', 'fluentcrm' );

	function edd_get_checkout_uri() {
		return 'https://www.gravitykit.com/checkout/';
	}
}
