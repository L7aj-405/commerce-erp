<?php

namespace App\Services\Finance\Export;

use RuntimeException;
use ZipArchive;

/**
 * Embeds one PNG at the top-left of the first sheet of a workbook written by OpenSpout, which has no drawing API. The
 * picture is added to the finished package as a standard DrawingML part (nothing external is referenced, the sheet stays
 * unprotected and editable). Every expected anchor in the package is checked: if the writer's output ever changes, the
 * export fails loudly instead of producing a workbook Excel would have to repair.
 */
final class XlsxHeaderImage
{
    /** English Metric Units per screen pixel. */
    private const EMU = 9525;

    private const INSET = 4;

    public static function embed(string $workbook, ReportLogo $logo, int $maxWidthPx, int $maxHeightPx): void
    {
        $zip = new ZipArchive;
        if ($zip->open($workbook) !== true) {
            throw new RuntimeException('Impossible d’ouvrir le classeur pour y placer le logo.');
        }

        [$width, $height] = $logo->fit($maxWidthPx, $maxHeightPx);
        $cx = (int) round($width * self::EMU);
        $cy = (int) round($height * self::EMU);
        $inset = self::INSET * self::EMU;

        $sheet = self::part($zip, 'xl/worksheets/sheet1.xml');
        $relations = self::part($zip, 'xl/worksheets/_rels/sheet1.xml.rels');
        $types = self::part($zip, '[Content_Types].xml');

        // The schema orders <drawing> before <legacyDrawing>.
        $sheet = self::insert($sheet, '<legacyDrawing ', '<drawing r:id="rIdHeaderImage"/>');
        $relations = self::insert($relations, '</Relationships>',
            '<Relationship Id="rIdHeaderImage" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/>');
        $types = self::insert($types, '</Types>',
            '<Default ContentType="image/png" Extension="png"/>'
            .'<Override ContentType="application/vnd.openxmlformats-officedocument.drawing+xml" PartName="/xl/drawings/drawing1.xml"/>');

        $drawing = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<xdr:oneCellAnchor><xdr:from><xdr:col>0</xdr:col><xdr:colOff>'.$inset.'</xdr:colOff><xdr:row>0</xdr:row><xdr:rowOff>'.$inset.'</xdr:rowOff></xdr:from>'
            .'<xdr:ext cx="'.$cx.'" cy="'.$cy.'"/>'
            .'<xdr:pic><xdr:nvPicPr><xdr:cNvPr id="1" name="Logo" descr="Logo"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>'
            .'<xdr:blipFill><a:blip r:embed="rIdLogo"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
            .'<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$cx.'" cy="'.$cy.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr>'
            .'</xdr:pic><xdr:clientData/></xdr:oneCellAnchor></xdr:wsDr>';
        $drawingRelations = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rIdLogo" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/logo.png"/>'
            .'</Relationships>';

        $written = $zip->addFromString('xl/worksheets/sheet1.xml', $sheet)
            && $zip->addFromString('xl/worksheets/_rels/sheet1.xml.rels', $relations)
            && $zip->addFromString('[Content_Types].xml', $types)
            && $zip->addFromString('xl/drawings/drawing1.xml', $drawing)
            && $zip->addFromString('xl/drawings/_rels/drawing1.xml.rels', $drawingRelations)
            && $zip->addFromString('xl/media/logo.png', $logo->png);

        if (! $zip->close() || ! $written) {
            throw new RuntimeException('Impossible de placer le logo dans le classeur.');
        }
    }

    private static function part(ZipArchive $zip, string $name): string
    {
        $content = $zip->getFromName($name);
        if ($content === false) {
            $zip->close();
            throw new RuntimeException('Structure de classeur inattendue : '.$name);
        }

        return $content;
    }

    private static function insert(string $xml, string $before, string $fragment): string
    {
        // The last occurrence: cell text is escaped, so a tag can only be markup.
        $at = strrpos($xml, $before);
        if ($at === false) {
            throw new RuntimeException('Structure de classeur inattendue.');
        }

        return substr_replace($xml, $fragment, $at, 0);
    }
}
