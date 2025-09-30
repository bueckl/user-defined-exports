<?php

namespace UserDefinedExports\Forms;

use ExcelExport\DataFormatter;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use SilverStripe\Control\Controller;
use SilverStripe\ORM\ArrayList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DataObjectInterface;
use SilverStripe\ORM\SS_List;
use SilverStripe\Security\Security;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\View\SSViewer;

class ExcelDataFormatter extends DataFormatter
{
    private static $api_base = 'api/v1/';

    protected $exportButtonName;
    protected $useLabelsAsHeaders = null;

    public function setExportButtonName($name): void
    {
        $this->exportButtonName = $name;
    }

    public function getExportButtonName()
    {
        return $this->exportButtonName;
    }

    public function supportedExtensions()
    {
        return ['xlsx'];
    }

    public function supportedMimeTypes()
    {
        return ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
    }

    public function convertDataObject(DataObjectInterface $do)
    {
        return $this->convertDataObjectSet(new ArrayList([$do]));
    }

    public function convertDataObjectSet(SS_List $set): string
    {
        $this->setHeader();
        $excel = $this->createSpreadsheet($set);
        return $this->getFileData($excel, 'Xlsx');
    }

    protected function setHeader(): void
    {
        Controller::curr()->getResponse()->addHeader('Content-Type', $this->supportedMimeTypes()[0]);
    }

    protected function getFieldsForObj($obj)
    {
        $dbFields = [];
        if (is_array($this->customFields)) {
            foreach ($this->customFields as $fieldName => $title) {
                if ($obj instanceof DataObject) {
                    if ($obj->hasField($fieldName) || method_exists($obj, "get{$fieldName}")) {
                        $dbFields[$fieldName] = $fieldName;
                    }
                    if ($hasOne = $obj->hasOne()) {
                        foreach ($hasOne as $relationship => $class) {
                            $parts = explode('.', $fieldName);
                            if (count($parts) === 2) {
                                $dbFields[$fieldName] = $parts[1];
                            }
                        }
                    }
                    if ($belongsTo = $obj->belongsTo()) {
                        foreach ($belongsTo as $relationship => $class) {
                            $parts = explode('.', $fieldName);
                            if (count($parts) === 2) {
                                $dbFields[$fieldName] = $parts[1];
                            }
                        }
                    }
                    if (method_exists($obj, $fieldName)) {
                        $dbFields[$fieldName] = '';
                    }
                }
            }
        } elseif (method_exists($obj, 'getExcelExportFields')) {
            $dbFields = $obj->getExcelExportFields();
        } else {
            $dbFields = $obj->inheritedDatabaseFields();
        }
        if (is_array($this->customAddFields)) {
            foreach ($this->customAddFields as $fieldName) {
                if ($obj instanceof DataObject && ($obj->hasField($fieldName) || method_exists($obj, "get{$fieldName}"))) {
                    $dbFields[$fieldName] = $fieldName;
                }
            }
        }
        $dbFields = ['ID' => 'Int'] + $dbFields;
        if (is_array($this->removeFields)) {
            $dbFields = array_diff_key($dbFields, array_combine($this->removeFields, $this->removeFields));
        }
        return $dbFields;
    }

    public function createSpreadsheet(SS_List $set): Spreadsheet
    {
        $first = $set->first();
        $excel = $this->setupExcel($first);
        $sheet = $excel->setActiveSheetIndex(0);
        if ($first) {
            $fields = $this->getFieldsForObj($first);
            $allFields = [];
            foreach ($fields as $field => $label) {
                if (method_exists($first, $field)) {
                    foreach ($first->$field() as $customField => $value) {
                        $allFields[$customField] = '';
                    }
                } else {
                    $allFields[$field] = $label;
                }
            }
            $this->headerRow($sheet, $allFields, $first, 6);
            foreach ($set as $item) {
                $this->addRow($sheet, $item, $fields);
            }
            $col = sizeof($fields);
            for ($i = 1; $i <= $col; $i++) {
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
            }
        }
        $this->addHeaderBranding($sheet);
        return $excel;
    }

    protected function addHeaderBranding(Worksheet $sheet): void
    {
        $drawing = new Drawing();
        $drawing->setName('Logo');
        $drawing->setDescription('Logo');
        $Logo = SiteConfig::current_site_config()->MainEvent()->EventLogo();
        if ($Logo && $Logo->exists()) {
            $drawing->setPath($Logo->AbsoluteLink());
            $drawing->setHeight(50);
            $drawing->setCoordinates('A1');
            $drawing->setWorksheet($sheet);
        }
        $sheet->getRowDimension('1')->setRowHeight(50);
        $sheet->mergeCells('A1:C1');
        $sheet->setCellValue('A2', SiteConfig::current_site_config()->MainEvent()->Title . ' - ' . $this->exportButtonName . ' Export');
        $sheet->mergeCells('A2:C2');
        $sheet->getStyle('A2')->getFont()->setBold(true)->setSize(11);
        $sheet->getStyle('A2')->getAlignment()->setVertical(Alignment::VERTICAL_TOP);
        $sheet->setCellValue('A3', 'Stand: ' . date('d.m.Y H:i'));
        $sheet->mergeCells('A3:C3');
        $sheet->getStyle('A3')->getFont()->setBold(false)->setSize(11);
        $sheet->getStyle('A3')->getAlignment()->setVertical(Alignment::VERTICAL_TOP);
        $sheet->setCellValue('A4', 'Internal use only');
        $sheet->mergeCells('A4:C4');
        $sheet->getStyle('A4')->getFont()->setBold(false)->setSize(11);
        $sheet->getStyle('A4')->getFont()->getColor()->setARGB(Color::COLOR_RED);
        $sheet->getStyle('A4')->getAlignment()->setVertical(Alignment::VERTICAL_TOP);
    }

    protected function setupExcel(?DataObjectInterface $do): Spreadsheet
    {
        $member = Security::getCurrentUser();
        $creator = $member ? $member->getName() : '';
        $singular = ($do instanceof DataObject) ? $do->i18n_singular_name() : '';
        $plural = ($do instanceof DataObject) ? $do->i18n_plural_name() : '';
        $excel = new Spreadsheet();
        $excel->getProperties()
            ->setCreator($creator)
            ->setTitle(_t('firebrandhq.EXCELEXPORT', '{singular} export', 'Title for the spread sheet export', ['singular' => $singular]))
            ->setDescription(_t('firebrandhq.EXCELEXPORT', 'List of {plural} exported out of a SilverStripe website', 'Description for the spread sheet export', ['plural' => $plural]));
        if ($plural) {
            $excel->getActiveSheet()->setTitle($plural);
        }
        $excel->getDefaultStyle()->getFont()->setName('Arial');
        return $excel;
    }

    protected function headerRow(Worksheet $sheet, array $fields, DataObjectInterface $do, int $rowOffset = 1): Worksheet
    {
        $row = $rowOffset;
        $col = 1;
        $customFields = is_array($this->customFields) ? $this->customFields : [];
        foreach ($fields as $field => $type) {
            $fieldLabel = array_key_exists($field, $customFields)
                ? ($customFields[$field] ?: ((method_exists($do, 'fieldLabel')) ? $do->fieldLabel($field) : $field))
                : ((method_exists($do, 'fieldLabel')) ? $do->fieldLabel($field) : $field);
            $cell = Coordinate::stringFromColumnIndex($col) . $row;
            $sheet->setCellValue($cell, $fieldLabel);
            $col++;
        }
        $endcol = Coordinate::stringFromColumnIndex($col - 1);
        $sheet->setAutoFilter("A{$row}:{$endcol}{$row}");
        $sheet->getStyle("A{$row}:{$endcol}{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:{$endcol}{$row}")->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setARGB(\PhpOffice\PhpSpreadsheet\Style\Color::COLOR_YELLOW);
        return $sheet;
    }

    protected function addRow(Worksheet $sheet, DataObjectInterface $item, array $fields): Worksheet
    {
        $row = $sheet->getHighestRow() + 1;
        $col = 1;
        foreach ($fields as $field => $type) {
            if ($item instanceof DataObject && ($item->hasField($field) || method_exists($item, "get{$field}"))) {
                $value = $item->$field;
                $cell = Coordinate::stringFromColumnIndex($col) . $row;
                if (in_array($field, ['Cell', 'Phone', 'UDID'], true)) {
                    $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue($cell, $value);
                }
                if (in_array($field, ['Events', 'Event', 'MemberSubEventsString'], true)) {
                    $sheet->getStyle($cell)->getAlignment()->setWrapText(true);
                }
            } elseif (method_exists($item, $field)) {
                $arrayData = $item->$field();
                $i = 0;
                foreach ($arrayData as $dataField => $dataValue) {
                    $cell = Coordinate::stringFromColumnIndex($col) . $row;
                    $sheet->setCellValue($cell, $dataValue);
                    if ($i !== count($arrayData) - 1) {
                        $col++;
                    }
                    $i++;
                }
            } else {
                if (method_exists($item, 'renderWith')) {
                    $viewer = SSViewer::fromString('$' . $field . '.RAW');
                    $value = $item->renderWith($viewer, true);
                } else {
                    $value = '';
                }
                $cell = Coordinate::stringFromColumnIndex($col) . $row;
                $sheet->setCellValue($cell, $value);
            }
            $col++;
        }
        return $sheet;
    }

    protected function getFileData(Spreadsheet $excel, string $format): string
    {
        $writer = IOFactory::createWriter($excel, $format);
        ob_start();
        $writer->save('php://output');
        return ob_get_clean();
    }

    public function getUseLabelsAsHeaders(): bool
    {
        return $this->useLabelsAsHeaders !== null ? $this->useLabelsAsHeaders : false;
    }

    public function setUseLabelsAsHeaders($value): self
    {
        $this->useLabelsAsHeaders = $value === null ? null : (bool) $value;
        return $this;
    }
}
