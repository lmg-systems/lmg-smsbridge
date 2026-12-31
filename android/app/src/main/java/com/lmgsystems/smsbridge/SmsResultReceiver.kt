package com.lmgsystems.smsbridge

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
            "com.lmgsystems.smsbridge.sent" -> {
                val wait = SmsSender.waits[id] ?: return
                if (resultCode != Activity.RESULT_OK && wait.error == null) {
                    wait.error = SmsSender.sentError(resultCode)
                }
                wait.latch.countDown()
            }
            "com.lmgsystems.smsbridge.delivered" -> {
                val pdu = intent.getByteArrayExtra("pdu") ?: return
                val format = intent.getStringExtra("format")
                val status = try { SmsMessage.createFromPdu(pdu, format)?.status ?: return } catch (e: Exception) { return }
                // GSM TP-Status: 0x00–0x1F done, 0x20–0x3F still trying, 0x40+ failed.
                val report = when {
                    status < 0x20 -> "delivered"
                    status >= 0x40 -> "undelivered"
                    else -> return
                }
                val prefs = Prefs(context)
                prefs.addReport(id, report, if (report == "undelivered") "TP-Status $status" else "")
                prefs.increment(report, GatewayService.today())
                val masked = intent.getStringExtra("masked") ?: "the recipient"
                if (report == "delivered") {
                    ActivityLog.add(context, ActivityLog.Kind.OK, "Delivered to $masked", "the operator confirmed it")
                } else {
                    ActivityLog.add(context, ActivityLog.Kind.ERROR, "Not delivered to $masked", "the operator gave up (status $status)")
                }
                StatusStore.step(id, 3, failed = report != "delivered")
                GatewayService.wake()
            }
        }
    }
}
