package net.lgsystems.smsbridge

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
    }

    private val sms: SmsManager =
        if (Build.VERSION.SDK_INT >= 31) context.getSystemService(SmsManager::class.java)
        else @Suppress("DEPRECATION") SmsManager.getDefault()

    /** Returns null when every part was sent, else the error. */
    fun send(id: String, to: String, text: String): String? {
        val parts = sms.divideMessage(text)
        val wait = Wait(parts.size)
        waits[id] = wait
        try {
            val sent = ArrayList<PendingIntent>()
            val delivered = ArrayList<PendingIntent?>()
            for (i in parts.indices) {
                sent.add(pending("sent", id, i))
                // Only the last part asks for a delivery report.
                delivered.add(if (i == parts.size - 1) pending("delivered", id, i) else null)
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

    private fun pending(kind: String, id: String, part: Int): PendingIntent {
        val intent = Intent(context, SmsResultReceiver::class.java)
            .setAction("net.lgsystems.smsbridge.$kind")
            .setData(Uri.parse("smsbridge://$kind/$id/$part"))
            .putExtra("id", id)
        return PendingIntent.getBroadcast(context, 0, intent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_MUTABLE)
    }
}
