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
 * Sekce nad query objektem: soubor jde v pořadí dotazu (řazení gridu), ne v pořadí, ve kterém řádky vrátí databáze.
 * Řádky se po dávkách načítají znovu podle uložených ID, pořadí proto určují ID.
 */

require __DIR__ . '/bootstrap.php';

#[ORM\Entity]
class OrderItem
{
	#[ORM\Id, ORM\Column]
	public int $id;

	#[ORM\Column]
	public string $name;

	/** @var Doctrine\Common\Collections\Collection<int, OrderTag> */
	#[ORM\OneToMany(targetEntity: OrderTag::class, mappedBy: 'item')]
	public Doctrine\Common\Collections\Collection $tags;

	public function getId(): int
	{
		return $this->id;
	}
}

#[ORM\Entity]
class OrderTag
{
	#[ORM\Id, ORM\Column]
	public int $id;

	#[ORM\ManyToOne(targetEntity: OrderItem::class, inversedBy: 'tags')]
	public OrderItem $item;
}

#[ORM\Entity]
class OrderExport implements Export
{
	use ExportTrait;

	#[ORM\Id, ORM\Column, ORM\GeneratedValue]
	protected ?int $id = null;

	public function getId(): ?int
	{
		return $this->id;
	}
}

class OrderItemQuery extends QueryObject
{
	public function getEntityClass(): string
	{
		return OrderItem::class;
	}

	protected function setDefaultOrder(): void
	{
		$this->orderBy(['name' => 'ASC']);
	}

	/** Vazba na kolekci zdvojí řádek položky s více štítky */
	public function withTags(): static
	{
		$this->filter[] = fn(Doctrine\ORM\QueryBuilder $qb) => $qb->leftJoin('e.tags', 't');
		return $this;
	}
}

/** Řadí podle sloupce ze selectu (AS HIDDEN): b a c dopředu, pak podle názvu */
class OrderItemHiddenColumnQuery extends OrderItemQuery
{
	protected function initSelect(Doctrine\ORM\QueryBuilder $qb): void
	{
		$qb->select('e')->addSelect("CASE WHEN e.name IN ('b', 'c') THEN 0 ELSE 1 END AS HIDDEN prio");
	}

	protected function setDefaultOrder(): void
	{
		$this->order = fn(Doctrine\ORM\QueryBuilder $qb) => $qb->orderBy('prio')->addOrderBy('e.name');
	}
}

/** initSelect() s parametrem, řazení podle názvu (výchozí) */
class OrderItemSelectParameterQuery extends OrderItemQuery
{
	protected function initSelect(Doctrine\ORM\QueryBuilder $qb): void
	{
		$qb->select('e')
			->addSelect('CASE WHEN e.name = :first THEN 0 ELSE 1 END AS HIDDEN prio')
			->setParameter('first', 'd');
	}
}

/** Hint query objektu - počítá, kolikrát se dotaz s ním sestavil */
class OrderItemHintQuery extends OrderItemQuery
{
	public int $hintCalls = 0;

	protected function init(): void
	{
		parent::init();
		$this->hints['exportTest'] = function () {
			$this->hintCalls++;
			return true;
		};
	}
}

final class OrderGenerator implements ExportFileGenerator
{
	public function generate(array $sections, string $identifier): string
	{
		return '/tmp/export.csv';
	}
}

function orderEntityManager(): EntityManager
{
	$config = new Configuration();
	$config->setMetadataDriverImpl(new class ([]) extends AttributeDriver {
		public function getAllClassNames(): array
		{
			return [OrderItem::class, OrderTag::class, OrderExport::class];
		}
	});
	$config->enableNativeLazyObjects(true);
	$em = new EntityManager(new Doctrine\ORM\EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config));
	(new SchemaTool($em))->createSchema(array_map(fn(string $class) => $em->getClassMetadata($class), [OrderItem::class, OrderTag::class, OrderExport::class]));
	foreach ([1 => 'c', 2 => 'a', 3 => 'd', 4 => 'b'] as $id => $name) {
		$em->getConnection()->insert('OrderItem', ['id' => $id, 'name' => $name]);
	}
	foreach ([1 => 2, 2 => 2, 3 => 4] as $id => $item) {
		$em->getConnection()->insert('OrderTag', ['id' => $id, 'item_id' => $item]);
	}

	return $em;
}

/** @return list<int> ID uložená v záznamu exportu */
function exportedIds(QueryObject $query, EntityManager $em): array
{
	$exporter = new Exporter(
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

	return $exporter->export(new ExportRequest('items', new ExportSection('items', $query, ['name' => 'Název']), new OrderGenerator()))->getSections()[0]['ids'];
}


test('ID jdou ve výchozím řazení dotazu', function () {
	$em = orderEntityManager();

	Assert::same([2, 4, 1, 3], exportedIds(new OrderItemQuery($em), $em));
});


test('ID jdou v řazení nastaveném na dotazu (řazení gridu)', function () {
	$em = orderEntityManager();

	Assert::same([3, 1, 4, 2], exportedIds((new OrderItemQuery($em))->orderBy(['name' => 'DESC']), $em));
});


test('vazba na kolekci ID nezdvojí, pořadí drží první výskyt', function () {
	$em = orderEntityManager();

	Assert::same([2, 4, 1, 3], exportedIds((new OrderItemQuery($em))->withTags(), $em));
});


test('řazení podle sloupce ze selectu (AS HIDDEN)', function () {
	$em = orderEntityManager();

	Assert::same([4, 1, 2, 3], exportedIds(new OrderItemHiddenColumnQuery($em), $em));
});


test('parametr nastavený v initSelect()', function () {
	$em = orderEntityManager();

	Assert::same([2, 4, 1, 3], exportedIds(new OrderItemSelectParameterQuery($em), $em));
});


test('dotaz na ID dostane hinty query objektu', function () {
	$query = new OrderItemHintQuery(orderEntityManager());
	// export sestaví s hinty i jiné dotazy, proto jen dotaz na ID
	$fetchOrderedIds = Closure::bind(fn(QueryObject $source) => self::fetchOrderedIds($source), null, Exporter::class);

	Assert::same([2, 4, 1, 3], $fetchOrderedIds($query));
	Assert::same(1, $query->hintCalls);
});
