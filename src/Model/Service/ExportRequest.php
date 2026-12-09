<?php

declare(strict_types=1);

namespace ADT\Exporter\Model\Service;

/**
 * Zadani exportu - jedine, co volajici (datagrid, formular, prikaz) sklada.
 * Sklada se z jedne ci vice sekci (Excel: sheet per sekce; CSV: prave jedna).
 * Selekce kazde sekce se materializuje V OKAMZIKU volani - viz ExportSection.
 *
 * Zadny popis selekce se sem NEPREDAVA: cim se vybiralo, se vycte ze
 * skutecne spustene query (dql + parameters + vycet ID v sekci) a preda
 * callbacku $onExport. Udaj dodany volajicim by byl neoveritelny a mohl by
 * se s realnym dotazem rozejit.
 */
final readonly class ExportRequest
{
	/** @var ExportSection[] */
	public array $sections;

	/**
	 * @param string $identifier lidsky citelny typ exportovanych dat
	 * @param ExportSection[]|ExportSection $sections
	 * @param ExportFileGenerator|BatchedExportFileGenerator $generator vytvori soubor
	 *        (sluzba, viz README); davkova varianta je pro exporty, ktere se nevejdou
	 *        do pameti
	 * @param string|null $email prijemce pri background zpracovani
	 * @param bool $forceBackground vynuti background zpracovani + e-mail
	 *        i pod syncRowLimit (automaticke reporty z cronu, kde neni
	 *        nikdo, kdo by si soubor stahl synchronne)
	 * @param int|null $fileRetentionDays jak dlouho soubor lezi, nez ho smaze
	 *        exporter:purge-files; null = vychozi z konfigurace. Pro exporty,
	 *        ktere se stahuji pozdeji nez bezne (napr. archiv po ukonceni smlouvy)
	 */
	public function __construct(
		public string $identifier,
		array|ExportSection $sections,
		public ExportFileGenerator|BatchedExportFileGenerator $generator,
		public ?string $email = null,
		public bool $forceBackground = false,
		public ?int $fileRetentionDays = null,
	) {
		if ($fileRetentionDays !== null && $fileRetentionDays < 1) {
			throw new \InvalidArgumentException('fileRetentionDays musi byt kladne cislo.');
		}
		$this->sections = is_array($sections) ? array_values($sections) : [$sections];
	}
}
