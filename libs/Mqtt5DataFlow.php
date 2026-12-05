<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker\Mqtt5;

final class DataFlow
{
    public const SEND_LIMIT = 240 * 1024;
    public const RECEIVE_BATCH_LIMIT = 8;
    public const SOCKET = '{984F62B0-BD0F-4FE5-B50A-B9B25CDED945}';
    public const RX = '{E1C0C14A-EBED-4D4B-ABDB-116358ED7F73}';
    public const TX = '{ABBADD64-766E-4533-9A67-E6A417D22F4B}';
    public const NATIVE_RX = '{7F7632D9-FA40-4F38-8DEA-C83CD4325A32}';
    public const NATIVE_TX = '{043EA491-0325-4ADD-8FC2-A30C8EEB4D3F}';
}
