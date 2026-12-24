<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/** PDF files for the tests of the kept original (plan-WP-18 decisions 7 and 55), put together here from nothing. */
final class UploadPdfs
{
    /**
     * A small lab report with this many pages of text.
     *
     * @param  array<int, string>  $more  further objects (number => body), or other bodies for the ones made here
     */
    public static function report(int $pages = 3, array $more = [], string $trailer = ''): string
    {
        $objects = $more + self::objects($pages);
        ksort($objects);

        return self::section("%PDF-1.7\n%\xE2\xE3\xCF\xD3\n", $objects, '/Size '.(max(array_keys($objects)) + 1)." /Root 1 0 R {$trailer}");
    }

    /** Saved with a password: its text cannot be read without one. */
    public static function locked(): string
    {
        $key = str_repeat('ab', 32);

        return self::report(1, [90 => "<< /Filter /Standard /V 2 /R 3 /Length 128 /P -44 /O <{$key}> /U <{$key}> >>"], '/Encrypt 90 0 R /ID [<00> <00>]');
    }

    /** Runs a script when it is opened. */
    public static function withScript(): string
    {
        return self::report(1, [1 => '<< /Type /Catalog /Pages 2 0 R /OpenAction << /S /JavaScript /JS (app.alert\(1\)) >> >>']);
    }

    /**
     * A report a lab has signed: the signature is added behind the finished file, as signing programs do, over every byte
     * but its own. The key and the certificate are made here and thrown away.
     */
    public static function signed(): string
    {
        $report = self::report(1);
        $room = 8192;
        $signature = '<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /adbe.pkcs7.detached /Name (Test Lab) /M (D:20270115060000Z) '
            .'/Reference [ << /Type /SigRef /TransformMethod /DocMDP /TransformParams << /Type /TransformParams /P 2 /V /1.2 >> >> ] '
            .'/ByteRange [0 0000000000 0000000000 0000000000] /Contents <'.str_repeat('0', $room).'> >>';
        $file = self::section($report, [
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [ 81 0 R ] /SigFlags 3 >> /Perms << /DocMDP 80 0 R >> >>',
            10 => str_replace('/Contents', '/Annots [ 81 0 R ] /Contents', self::objects(1)[10]),
            80 => $signature,
            81 => '<< /Type /Annot /Subtype /Widget /FT /Sig /T (Signature1) /V 80 0 R /P 10 0 R /Rect [ 0 0 0 0 ] /F 132 >>',
        ], '/Size 82 /Root 1 0 R /Prev '.self::startOfXref($report));

        $open = (int) strpos($file, '/Contents <000') + strlen('/Contents ');
        $close = $open + $room + 2;
        $file = str_replace('/ByteRange [0 0000000000 0000000000 0000000000]',
            sprintf('/ByteRange [0 %-10d %-10d %-10d]', $open, $close, strlen($file) - $close), $file);
        $seal = bin2hex(self::sign(substr($file, 0, $open).substr($file, $close)));

        return substr($file, 0, $open + 1).str_pad($seal, $room, '0').substr($file, $close - 1);
    }

    /** @return array<int, string> */
    private static function objects(int $pages): array
    {
        $kids = '';
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        for ($page = 1; $page <= $pages; $page++) {
            $text = "BT /F1 18 Tf 60 760 Td (Haemoglobin 13.5 g/dL, page {$page}) Tj ET";
            $at = $page * 10;
            $kids .= "{$at} 0 R ";
            $objects[$at] = '<< /Type /Page /Parent 2 0 R /MediaBox [ 0 0 595 842 ] /Resources << /Font << /F1 3 0 R >> >> /Contents '.($at + 1).' 0 R >>';
            $objects[$at + 1] = '<< /Length '.strlen($text)." >>\nstream\n{$text}\nendstream";
        }
        $objects[2] = "<< /Type /Pages /Kids [ {$kids}] /Count {$pages} >>";

        return $objects;
    }

    /** @param  array<int, string>  $objects  number => body */
    private static function section(string $before, array $objects, string $trailer): string
    {
        $file = $before;
        $xref = "xref\n0 1\n0000000000 65535 f \n";
        foreach ($objects as $number => $body) {
            $xref .= "{$number} 1\n".sprintf('%010d 00000 n ', strlen($file))."\n";
            $file .= "{$number} 0 obj\n{$body}\nendobj\n";
        }

        return $file.$xref."trailer\n<< {$trailer} >>\nstartxref\n".strlen($file)."\n%%EOF\n";
    }

    private static function startOfXref(string $file): int
    {
        return (int) substr($file, (int) strrpos($file, 'startxref') + strlen("startxref\n"));
    }

    /** The detached signature (CMS, DER) of these bytes by a fresh test certificate. */
    private static function sign(string $bytes): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $request = $key === false ? false : openssl_csr_new(['commonName' => 'Test Lab'], $key);
        $certificate = $request instanceof \OpenSSLCertificateSigningRequest ? openssl_csr_sign($request, null, $key, 1) : false;
        $in = (string) tempnam(sys_get_temp_dir(), 'sign');
        $out = (string) tempnam(sys_get_temp_dir(), 'sign');
        try {
            file_put_contents($in, $bytes);
            if ($certificate === false || ! openssl_cms_sign($in, $out, $certificate, $key, [], OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER)) {
                throw new RuntimeException('UploadPdfs: the test file could not be signed');
            }

            return (string) file_get_contents($out);
        } finally {
            unlink($in);
            unlink($out);
        }
    }
}
