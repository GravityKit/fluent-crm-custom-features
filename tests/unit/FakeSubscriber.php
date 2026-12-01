<?php

namespace CustomCRM\Tests;

/**
 * Stands in for FluentCrm\App\Models\Subscriber: id, email and getWpUserId().
 */
class FakeSubscriber {
	public $id;
	public $email;
	private $user_id;

	public function __construct( int $id, string $email, int $user_id = 0 ) {
		$this->id      = $id;
		$this->email   = $email;
		$this->user_id = $user_id;
	}

	public function getWpUserId() {
		return $this->user_id;
	}
}
