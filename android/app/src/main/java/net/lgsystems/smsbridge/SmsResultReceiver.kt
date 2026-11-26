package net.lgsystems.smsbridge

import android.app.Activity
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.telephony.SmsMessage

/** Receives the radio's answers: part sent (or not) and the operator's delivery report. */
class SmsResultReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val id = intent.getStringExtra("id") ?: return
        when (intent.action) {
            "net.lgsystems.smsbridge.sent" -> {
                val wait = SmsSender.waits[id] ?: return
                if (resultCode != Activity.RESULT_OK && wait.error == null) {
                    wait.error = SmsSender.sentError(resultCode)
                }
                wait.latch.countDown()
            }
            "net.lgsystems.smsbridge.delivered" -> {
                val pdu = intent.getByteArrayExtra("pdu") ?: return
                val format = intent.getStringExtra("format")
                val status = try { SmsMessage.createFromPdu(pdu, format)?.status ?: return } catch (e: Exception) { return }
                // GSM TP-Status: 0x00–0x1F done, 0x20–0x3F still trying, 0x40+ failed.
                val report = when {
                    status < 0x20 -> "delivered"
                    status >= 0x40 -> "undelivered"
                    else -> return
                }
                Prefs(context).addReport(id, report, if (report == "undelivered") "TP-Status $status" else "")
                GatewayService.wake()
            }
        }
    }
}
