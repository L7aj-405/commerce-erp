<?php

namespace App\Enums;

/** PUR-04: how a purchasing document reached a supplier. */
enum SupplierCommunicationChannel: string
{
    case Email = 'email';
    case WhatsAppLink = 'whatsapp_link';
    case Download = 'download';
}
