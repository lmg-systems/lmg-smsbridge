package com.lmgsystems.smsbridge

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.provider.Telephony

/**
 * Every SMS the phone receives (SMS_RECEIVED; the app does not need to be the default SMS app, and the
 * phone's own SMS app keeps its copy). The parts of a long message are joined; the message waits in
 * [Inbound]'s queue until the gateway forwards it to the server.
 */
class InboundReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != Telephony.Sms.Intents.SMS_RECEIVED_ACTION) return
        val prefs = Prefs(context)
        if (!prefs.paired || !prefs.forwardInbound || !prefs.serverInbound) return
        val sim = intent.getIntExtra("android.telephony.extra.SUBSCRIPTION_INDEX", intent.getIntExtra("subscription", -1))
        if (!Inbound.isSendingSim(sim)) return
        val parts = Telephony.Sms.Intents.getMessagesFromIntent(intent)?.filterNotNull().orEmpty()
        if (parts.isEmpty()) return
        val now = System.currentTimeMillis()
        // One broadcast may carry several messages; the parts of each come from the same sender, in order.
        parts.groupBy { it.originatingAddress ?: it.displayOriginatingAddress ?: "" }.forEach { (address, list) ->
            if (address.isEmpty()) return@forEach
            val body = list.joinToString("") { it.messageBody ?: "" }
            if (Inbound.add(context, address, body, list.first().timestampMillis, now, list.size, sim)) {
                ActivityLog.add(context, ActivityLog.Kind.INFO, "SMS received", "from ${maskNumber(address)} · waiting to be forwarded")
            }
        }
        GatewayService.wake()
    }
}
