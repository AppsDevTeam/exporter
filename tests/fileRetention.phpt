<?php

declare(strict_types=1);

use ADT\Exporter\Model\Service\ExportFileGenerator;
use ADT\Exporter\Model\Service\ExportRequest;
use ADT\Exporter\Model\Service\ExportSection;
use Tester\Assert;

/**
 * Vlastni retence souboru exportu (ExportRequest::$fileRetentionDays). Bez ni plati
 * vychozi z konfigurace - stavajici volajici se nesmi zmenit nic.
 */

require __DIR__ . '/bootstrap.php';

function retentionRequest(?int $days = null): ExportRequest
{
	$generator = new class implements ExportFileGenerator {
		public function generate(array $sections, string $identifier): string
		{
			return '/tmp/export.csv';
		}
	};

	return func_num_args() === 0
		? new ExportRequest('order-payments', new ExportSection('items', [['a' => 1]], []), $generator)
		: new ExportRequest('termination-archive', new ExportSection('items', [['a' => 1]], []), $generator, fileRetentionDays: $days);
}


test('bez vlastni retence plati vychozi z konfigurace', function () {
	Assert::null(retentionRequest()->fileRetentionDays);
});


test('vlastni retence se prenese', function () {
	Assert::same(90, retentionRequest(90)->fileRetentionDays);
});


test('nulova nebo zaporna retence je chyba - soubor by se smazal hned', function () {
	Assert::exception(fn() => retentionRequest(0), InvalidArgumentException::class);
	Assert::exception(fn() => retentionRequest(-1), InvalidArgumentException::class);
});
