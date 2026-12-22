<?php

declare(strict_types=1);

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\DoctrineComponents\EntityManager;
use ADT\DoctrineComponents\QueryObject\QueryObject;
use ADT\Exporter\Model\Entities\Export;
use ADT\Exporter\Model\Entities\ExportTrait;
use ADT\Exporter\Model\Service\DefaultExportMailFactory;
use ADT\Exporter\Model\Service\Exporter;
use ADT\Exporter\Model\Service\ExportFileGenerator;
use ADT\Exporter\Model\Service\ExportFileStorage;
use ADT\Exporter\Model\Service\ExportRequest;
use ADT\Exporter\Model\Service\ExportSection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\SchemaTool;
use Nette\Application\LinkGenerator;
use Nette\Mail\Mailer;
use Nette\Mail\Message;
use Tester\Assert;

/**
 * Dotaz nad jinym spojenim, nez ma exporter (oddelene uloziste logu), exporter podle ID
 * znovu nenacte - soubor by vysel prazdny. Predava se proto jako hotove radky s dotazem a ID.
 */

require __DIR__ . '/bootstrap.php';

#[ORM\Entity]
class RenderedRowsLog
{
	#[ORM\Id, ORM\Column]
	public int $id;

	#[ORM\Column]
	public string $url;
}

#[ORM\Entity]
class RenderedRowsExport implements Export
{
	use ExportTrait;

	#[ORM\Id, ORM\Column, ORM\GeneratedValue]
	protected ?int $id = null;

	public function getId(): ?int
	{
		return $this->id;
	}
}

class RenderedRowsLogQuery extends QueryObject
{
	public function getEntityClass(): string
	{
		return RenderedRowsLog::class;
	}

	protected function setDefaultOrder(): void
	{
	}
}

final class RenderedRowsGenerator implements ExportFileGenerator
{
	public array $sections = [];

	public function generate(array $sections, string $identifier): string
	{
		$this->sections = $sections;
		return '/tmp/export.csv';
	}
}

function createEntityManager(): EntityManager
{
	$config = new Configuration();
	$config->setMetadataDriverImpl(new class ([]) extends AttributeDriver {
		public function getAllClassNames(): array
		{
			return [RenderedRowsLog::class, RenderedRowsExport::class];
		}
	});
	$config->enableNativeLazyObjects(true);
	$em = new EntityManager(new Doctrine\ORM\EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config));
	(new SchemaTool($em))->createSchema([$em->getClassMetadata(RenderedRowsLog::class), $em->getClassMetadata(RenderedRowsExport::class)]);

	return $em;
}

function createExporter(EntityManager $em): Exporter
{
	return new Exporter(
		$em,
		(new ReflectionClass(BackgroundQueue::class))->newInstanceWithoutConstructor(),
		new class implements Mailer {
			public function send(Message $mail): void
			{
			}
		},
		(new ReflectionClass(DefaultExportMailFactory::class))->newInstanceWithoutConstructor(),
		new class implements ExportFileStorage {
			public function attach(Export $export, string $tmpPath): void
			{
			}

			public function getLocalPath(Export $export): ?string
			{
				return null;
			}

			public function purge(Export $export): void
			{
			}
		},
		(new ReflectionClass(LinkGenerator::class))->newInstanceWithoutConstructor(),
		syncRowLimit: 500,
		downloadLink: 'Export:download',
	);
}


test('dotaz nad jinym spojenim nejde znovu nacist', function () {
	$em = createEntityManager();
	$exporter = createExporter($em);

	Assert::true($exporter->canReload(new RenderedRowsLogQuery($em)));
	Assert::false($exporter->canReload(new RenderedRowsLogQuery(createEntityManager())));
});


test('hotove radky jdou do souboru, do udalosti jen ID a dotaz a po zpracovani zmizi', function () {
	$em = createEntityManager();
	$exporter = createExporter($em);
	$generator = new RenderedRowsGenerator();
	$events = [];
	$exporter->onExport[] = function (Export $export, ExportRequest $request, array $sections, int $rowCount) use (&$events): void {
		$events[] = [$sections, $rowCount];
	};

	$query = (new RenderedRowsLogQuery(createEntityManager()))->by('url', '/a');
	$export = $exporter->export(new ExportRequest(
		'logs',
		new ExportSection('log', [['/a 1'], ['/a 2']], ['url' => 'URL'], query: $query, ids: [7, 5]),
		$generator,
	));

	Assert::same(['log' => ['items' => [['/a 1'], ['/a 2']], 'columns' => ['URL']]], $generator->sections);

	[[$sections, $rowCount]] = $events;
	Assert::same(2, $rowCount);
	Assert::same([7, 5], $sections[0]['ids']);
	Assert::null($sections[0]['rows']);
	Assert::same(RenderedRowsLog::class, $sections[0]['entityClass']);
	Assert::same(['url'], $sections[0]['fields']);
	Assert::contains('WHERE', $sections[0]['dql']);
	Assert::same(['/a'], array_values($sections[0]['parameters']));

	Assert::notNull($export->getProcessedAt());
	Assert::null($export->getSections()[0]['rows']);
	Assert::same([7, 5], $export->getSections()[0]['ids']);
});


test('agregat bez dotazu zustava v zaznamu i udalosti', function () {
	$em = createEntityManager();
	$exporter = createExporter($em);
	$rows = null;
	$exporter->onExport[] = function (Export $export, ExportRequest $request, array $sections) use (&$rows): void {
		$rows = $sections[0]['rows'];
	};

	$export = $exporter->export(new ExportRequest('summary', new ExportSection('summary', [['a' => 1]], ['a' => 'A']), new RenderedRowsGenerator()));

	Assert::same([['a' => 1]], $rows);
	Assert::same([['a' => 1]], $export->getSections()[0]['rows']);
});


test('dotaz a ID patri k sobe a ID je ke kazdemu radku', function () {
	$query = new RenderedRowsLogQuery(createEntityManager());

	Assert::exception(fn() => new ExportSection('log', [['a']], [], query: $query), InvalidArgumentException::class);
	Assert::exception(fn() => new ExportSection('log', [['a']], [], query: $query, ids: [1, 2]), InvalidArgumentException::class);
	Assert::true((new ExportSection('log', [], [], query: $query, ids: []))->isRawRows());
});
