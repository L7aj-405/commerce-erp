<?php

return [
    'financials_need_reception' => 'The return must be received before its financial processing.',
    'refund_awaits_credit' => 'The credit note of this return must be issued before any refund (financial processing pending).',
    'refund_exceeds_owed' => 'The refund exceeds the amount actually owed back to the customer on this order.',
    'refund_precision' => 'The refunded amount must be expressed in the currency\'s minor unit (at most :decimals decimals).',
    'destination_required' => 'Choose the receiving warehouse for :product.',
    'destination_not_allowed' => 'The warehouse chosen for :product is not allowed (inactive, another organization or another store).',
    'destination_inactive' => 'The receiving warehouse of :product is no longer active. Cancel this return and recreate it with another warehouse.',
    'select_lines' => 'Select at least one item to return, with a quantity greater than zero.',
    'line_fully_claimed' => 'The item :product has already been returned in full (or is on a pending return). No further return is possible.',
    'bonus_must_follow' => 'Returning :product while keeping the free item :bonus is not allowed: the offer no longer applies. Also return :quantity unit(s) of :bonus.',
    'nothing_returnable_for_exchange' => 'Every delivered unit has already been returned or is awaiting reception.',
    'exchange_amounts_changed' => 'The amounts changed since the simulation. Review the updated figures and confirm again.',
];
