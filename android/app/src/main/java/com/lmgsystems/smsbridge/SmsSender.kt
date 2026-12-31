package com.lmgsystems.smsbridge

import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.telephony.SmsManager
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit

/** Sends one SMS (split into parts when needed) and waits for the radio's answer. */
class SmsSender(private val context: Context) {

    class Wait(parts: Int) {
        val latch = CountDownLatch(parts)
        @Volatile var error: String? = null
    }

    companion object {
        val waits = ConcurrentHashMap<String, Wait>()

        /** Android's RESULT_* constants by value, e.g. 4 → "RESULT_ERROR_NO_SERVICE". */
        private val resultNames: Map<Int, String> by lazy {
            SmsManager::class.java.fields
                .filter { it.name.startsWith("RESULT_") && it.type == Int::class.javaPrimitiveType }
                .groupBy({ it.getInt(null) }, { it.name })
                .mapValues { (_, names) -> names.first { !it.startsWith("RESULT_RIL_") || names.size == 1 } }
        }

        fun sentError(code: Int): String = resultNames[code]?.let { "$it ($code)" } ?: "error $code"

        /** Plain-language reading of an error from [sentError] (the server's admin page says the same). */
        fun describe(error: String): String = when {
            listOf("RIL_MODEM_ERR", "INVALID_ARGUMENTS", "INVALID_SMS_FORMAT", "ENCODING_ERR", "INVALID_SMSC_ADDRESS").any { it in error } ->
                "The modem refused it — the number may be wrong or incomplete"
            listOf("NO_SERVICE", "RADIO_OFF", "RADIO_NOT_AVAILABLE", "NETWORK_NOT_READY", "SIM_ABSENT").any { it in error } ->
                "No mobile network: no signal, airplane mode or no SIM"
            listOf("NETWORK_REJECT", "OPERATION_NOT_ALLOWED", "SMS_SEND_FAIL_RETRY", "REQUEST_NOT_SUPPORTED").any { it in error } ->
                "The operator rejected it — check the SIM's credit and SMS service"
            "NO_DEFAULT_SMS_APP" in error -> "Android needs a default SMS app on this phone"
            "LIMIT_EXCEEDED" in error -> "Android's own limit on SMS sent by an app was reached"
            "SHORT_CODE" in error -> "Android blocked a message to a short (premium) number"
            "FDN_CHECK_FAILURE" in error -> "The SIM only allows numbers on its fixed dialling list"
            "no answer from the radio" in error -> "The phone's radio did not answer in time"
            else -> error
        }
    }

    private val sms: SmsManager =
        if (Build.VERSION.SDK_INT >= 31) context.getSystemService(SmsManager::class.java)
        else @Suppress("DEPRECATION") SmsManager.getDefault()

    /** SMS parts of the last message sent. */
    var lastParts = 0
        private set

    /** Returns null when every part was sent, else the error. */
    fun send(id: String, to: String, text: String): String? {
        val masked = maskNumber(to)
        val parts = sms.divideMessage(text)
        lastParts = parts.size
        val wait = Wait(parts.size)
        waits[id] = wait
        try {
            val sent = ArrayList<PendingIntent>()
            val delivered = ArrayList<PendingIntent?>()
            for (i in parts.indices) {
                sent.add(pending("sent", id, i, masked))
                // Only the last part asks for a delivery report.
                delivered.add(if (i == parts.size - 1) pending("delivered", id, i, masked) else null)
            }
            if (parts.size == 1) sms.sendTextMessage(to, null, parts[0], sent[0], delivered[0])
            else sms.sendMultipartTextMessage(to, null, parts, sent, delivered)

            if (!wait.latch.await(90, TimeUnit.SECONDS)) return "no answer from the radio"
            return wait.error
        } catch (e: Exception) {
            return e.message ?: e.javaClass.simpleName
        } finally {
            waits.remove(id)
        }
    }

    private fun pending(kind: String, id: String, part: Int, masked: String): PendingIntent {
        val intent = Intent(context, SmsResultReceiver::class.java)
            .setAction("com.lmgsystems.smsbridge.$kind")
            .setData(Uri.parse("smsbridge://$kind/$id/$part"))
            .putExtra("id", id)
            .putExtra("masked", masked)
        return PendingIntent.getBroadcast(context, 0, intent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_MUTABLE)
    }
}
