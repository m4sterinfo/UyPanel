<?php

class RemoteImportCommand implements CommandInterface {

	public function getName(): string {
		return 'remote_import';
	}

	public function getDescription(): string {
		return 'Remote Import — SSH dump from old panel server into uypanel_migrate';
	}

	public function execute(array $rArgs): int {
		// remote_import requires admin bootstrap (CONTEXT_ADMIN) for $_INFO credentials
		require INCLUDES_PATH . 'admin.php';

		require __DIR__ . '/../remote_import_logic.php';

		return 0;
	}
}
