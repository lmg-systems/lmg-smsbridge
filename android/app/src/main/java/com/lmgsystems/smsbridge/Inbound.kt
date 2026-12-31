package com.lmgsystems.smsbridge

import android.Manifest
import android.content.Context
import android.content.SharedPreferences
import android.content.pm.PackageManager
import android.provider.Telephony
import android.telephony.PhoneNumberUtils
import android.telephony.SubscriptionManager
import android.telephony.TelephonyManager
import org.json.JSONArray
import org.json.JSONObject
import java.security.MessageDigest

/**
 * Incoming SMS on their way to the server (docs/inbound-sms.md §3.1): a small local queue that keeps
 * each message until the server confirms it, so nothing is lost without network.
 *
 * Messages reach the queue in two ways: [InboundReceiver] (as they arrive) and [sweep] (the phone's
 * SMS inbox, for those that arrived while the app could not run: after a reboot, before the first
 * unlock, or after the app was stopped). Both give a message the same id, so it is sent once.
 */
object Inbound {
    private const val KEEP_IDS = 300
    private val lock = Any()

    private fun p(context: Context): SharedPreferences =
        context.applicationContext.getSharedPreferences("smsbridge_inbound", Context.MODE_PRIVATE)

    fun canReceive(context: Context) =
        context.checkSelfPermission(Manifest.permission.RECEIVE_SMS) == PackageManager.PERMISSION_GRANTED

    fun canRead(context: Context) =
        context.checkSelfPermission(Manifest.permission.READ_SMS) == PackageManager.PERMISSION_GRANTED

    /** Same message, same id, whether it came from the broadcast or from the inbox. */
    fun idOf(address: String, sentAtMillis: Long, body: String): String {
        val digest = MessageDigest.getInstance("SHA-256").digest("$address|${sentAtMillis / 1000}|$body".toByteArray())
        return digest.joinToString("") { "%02x".format(it) }.take(32)
    }

    /** The number in international form, worked out with the country of the phone's network (null = not a number / unknown). */
    fun e164(context: Context, address: String): String? {
        if (address.any { it.isLetter() }) return null
        val tm = context.getSystemService(TelephonyManager::class.java)
        val country = tm.networkCountryIso.ifEmpty { tm.simCountryIso }.uppercase()
        if (country.isEmpty()) return null
        return PhoneNumberUtils.formatNumberToE164(address, country)
    }

    /** Only the SIM used for sending (on a dual-SIM phone the other SIM's messages are not forwarded). */
    fun isSendingSim(subscriptionId: Int): Boolean {
        val sending = SubscriptionManager.getDefaultSmsSubscriptionId()
        return subscriptionId < 0 || sending == SubscriptionManager.INVALID_SUBSCRIPTION_ID || subscriptionId == sending
    }

    /** Adds a message to the queue unless it is already there or was already forwarded. Returns true when added. */
    fun add(context: Context, address: String, body: String, sentAtMillis: Long, receivedAtMillis: Long, parts: Int, sim: Int): Boolean {
        val id = idOf(address, sentAtMillis, body)
        synchronized(lock) {
            val prefs = p(context)
            val done = JSONArray(prefs.getString("forwarded_ids", "[]"))
            for (i in 0 until done.length()) if (done.getString(i) == id) return false
            val queue = JSONArray(prefs.getString("queue", "[]"))
            for (i in 0 until queue.length()) if (queue.getJSONObject(i).getString("id") == id) return false
            queue.put(JSONObject().put("id", id).put("from", address).put("from_e164", e164(context, address) ?: "")
                .put("text", body).put("received_at", receivedAtMillis / 1000).put("parts", parts).put("sim", sim))
            prefs.edit().putString("queue", queue.toString()).commit()
        }
        StatusStore.changed()
        return true
    }

    fun waiting(context: Context): List<JSONObject> = synchronized(lock) {
        val queue = JSONArray(p(context).getString("queue", "[]"))
        (0 until queue.length()).map { queue.getJSONObject(it) }
    }

    /** The server has these: out of the queue, remembered so the inbox sweep does not send them again. */
    fun confirm(context: Context, ids: Collection<String>) {
        if (ids.isEmpty()) return
        synchronized(lock) {
            val prefs = p(context)
            val queue = JSONArray(prefs.getString("queue", "[]"))
            val left = JSONArray()
            for (i in 0 until queue.length()) queue.getJSONObject(i).let { if (it.getString("id") !in ids) left.put(it) }
            val done = JSONArray(prefs.getString("forwarded_ids", "[]"))
            ids.forEach { done.put(it) }
            val kept = JSONArray()
            for (i in maxOf(0, done.length() - KEEP_IDS) until done.length()) kept.put(done.getString(i))
            val day = GatewayService.today()
            prefs.edit().putString("queue", left.toString()).putString("forwarded_ids", kept.toString())
                .putInt("forwarded_$day", prefs.getInt("forwarded_$day", 0) + ids.size).commit()
        }
        StatusStore.changed()
    }

    /** Forwarding switched off (on the phone or on the server): what waits is dropped. */
    fun clear(context: Context) {
        synchronized(lock) { p(context).edit().putString("queue", "[]").commit() }
        StatusStore.changed()
    }

    fun forwardedToday(context: Context) = p(context).getInt("forwarded_${GatewayService.today()}", 0)

    /**
     * Looks in the phone's SMS inbox for messages received since the last look and queues them.
     * The first time it only notes where the inbox is, so old messages are never sent. Returns how many it queued.
     */
    fun sweep(context: Context): Int {
        if (!canRead(context)) return 0
        val prefs = p(context)
        val cursor = prefs.getLong("inbox_cursor", 0)
        if (cursor == 0L) {
            prefs.edit().putLong("inbox_cursor", System.currentTimeMillis()).apply()
            return 0
        }
        var added = 0
        var last = cursor
        val columns = arrayOf(Telephony.Sms.ADDRESS, Telephony.Sms.BODY, Telephony.Sms.DATE, Telephony.Sms.DATE_SENT,
            Telephony.Sms.SUBSCRIPTION_ID)
        try {
            context.contentResolver.query(Telephony.Sms.Inbox.CONTENT_URI, columns, "${Telephony.Sms.DATE} > ?",
                arrayOf(cursor.toString()), "${Telephony.Sms.DATE} ASC LIMIT 200")?.use { c ->
                while (c.moveToNext()) {
                    val address = c.getString(0) ?: continue
                    val body = c.getString(1) ?: ""
                    val date = c.getLong(2)
                    val sent = c.getLong(3).takeIf { it > 0 } ?: date
                    last = maxOf(last, date)
                    if (!isSendingSim(c.getInt(4))) continue
                    if (add(context, address, body, sent, date, 1, c.getInt(4))) added++
                }
            }
        } catch (e: Exception) {
            return 0
        }
        prefs.edit().putLong("inbox_cursor", last).apply()
        return added
    }
}
