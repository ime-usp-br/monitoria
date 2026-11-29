<?php

return [
	// Executa o pdflatex por um wrapper que força -no-shell-escape e restringe
	// openin/openout. Pode ser sobrescrito por LARATEX_PATH em ambientes que
	// já instalem um wrapper equivalente.
	'binPath' => env('LARATEX_PATH', base_path('scripts/pdflatex-safe.sh')),

	// Folder in your storage folder where you would like to store the temp files created by LaraTeX
	'tempPath' => 'app/',

	'bibTexPath' => env('LARATEX_BIBTEX_PATH', 'bibtex'),

	'teardown' => (bool) env('LARATEX_TEARDOWN', true),

	'timeout' => (int) env('LARATEX_TIMEOUT', 120),
];
