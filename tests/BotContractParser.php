<?php
class BotContractParser extends Parser {
	/** @param BotContractChecker $checker */
	public function __construct( $checker ) {
		$this->deadCheck = $checker;
		$this->commObject = (object)[ 'db' => (object)[ 'dbValues' => [
			17 => [ 'last_deadCheck' => 300 ],
			21 => [ 'last_deadCheck' => 100 ],
			35 => [ 'last_deadCheck' => 200 ]
		] ] ];
	}

	/** @inheritDoc */
	protected function pauseBetweenCheckRounds() {
	}

	/**
	 * @param array &$batch
	 * @return array
	 */
	public function checkBatch( &$batch ) {
		return $this->checkLinksWithinHostBudget( $batch );
	}
}
