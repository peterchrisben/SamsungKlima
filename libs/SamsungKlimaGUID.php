<?php

declare(strict_types=1);

/** GUIDs of the modules and of the data flow between gateway and air conditioners. */
final class SamsungKlimaGUID
{
    public const GATEWAY = '{DCAB97AB-3773-4363-9388-0275E35EFFF9}';
    public const CONFIGURATOR = '{684F0C7B-2555-4058-972A-2F67F763EE12}';
    public const DEVICE = '{86669E00-BF34-4503-A359-022F15FA0262}';

    /** Gateway → air conditioners (new values, "fetch your data again"). */
    public const TO_DEVICE = '{A2418DEA-F3E1-4287-95B9-9438061B410E}';
    /** Air conditioners and configurator → gateway (ask for data, send a command). */
    public const TO_GATEWAY = '{B00840DD-9D93-4431-BA09-90DC5817CA6A}';

    public const MQTT_SERVER = '{C6D2AEB3-6E1F-4B2E-8E69-3A1A00246850}';
    public const MQTT_TX = '{043EA491-0325-4ADD-8FC2-A30C8EEB4D3F}';
    public const WEBFRONT = '{3565B1F2-8F7B-4311-A4B6-1BF1D868F39E}';
    /** Module "Pushover" (Store), function TUPO_SendMessage. */
    public const PUSHOVER = '{CAA4B646-5571-4B72-8897-7A3739B25C99}';
    public const ARCHIVE = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
}
