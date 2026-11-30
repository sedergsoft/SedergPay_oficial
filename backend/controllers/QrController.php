<?php

declare(strict_types=1);

namespace app\controllers;

use app\Infrastructure\Identity\QrSigner;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Yii;
use yii\web\Controller;
use yii\web\Response;

/**
 * Sirve un QR en PNG para incrustarlo en correos mediante una URL HTTPS.
 *
 * Los clientes de correo (Gmail, Outlook, Apple Mail) bloquean las imagenes
 * `data:` y muchos proveedores las eliminan al sanitarizar el HTML. El correo
 * referencia este endpoint con la carga firmada con HMAC (ver QrSigner) para
 * que solo los enlaces generados por la plataforma puedan renderizar un QR.
 */
final class QrController extends Controller
{
    public $enableCsrfValidation = false;

    public function actionImage(string $d = '', string $s = ''): Response
    {
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_RAW;
        $response->headers->set('Content-Type', 'image/png');
        $response->headers->set('Cache-Control', 'public, max-age=86400');

        $payload = QrSigner::decode($d);
        if ($payload === null || !QrSigner::isValid($payload, $s)) {
            $response->setStatusCode(403);
            $response->headers->set('Content-Type', 'text/plain; charset=UTF-8');
            $response->headers->set('Cache-Control', 'no-store');
            $response->content = 'Forbidden';

            return $response;
        }

        try {
            $options = new QROptions([
                'outputType' => QROutputInterface::GDIMAGE_PNG,
                'imageBase64' => false,
                'scale' => 6,
                'imageTransparent' => false,
            ]);
            $png = (new QRCode($options))->render($payload);
        } catch (\Throwable $exception) {
            Yii::warning('QR endpoint generation failed: ' . $exception->getMessage(), __METHOD__);
            $response->setStatusCode(500);
            $response->headers->set('Content-Type', 'text/plain; charset=UTF-8');
            $response->headers->set('Cache-Control', 'no-store');
            $response->content = 'QR generation failed';

            return $response;
        }

        $response->content = is_string($png) ? $png : '';

        return $response;
    }
}
