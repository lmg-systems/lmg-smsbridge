package net.lgsystems.smsbridge

import android.content.Context
import android.content.SharedPreferences
import org.json.JSONArray
import org.json.JSONObject

/** Settings, the queue of reports still to send to the server, and the status shown on screen. */
class Prefs(private val context: Context) {
    private val p: SharedPreferences =
        context.applicationContext.getSharedPreferences("smsbridge", Context.MODE_PRIVATE)

    var server: String
        get() = p.getString("server", "") ?: ""
        set(v) = p.edit().putString("server", v.trimEnd('/')).apply()
    var token: String
        get() = p.getString("token", "") ?: ""
        set(v) = p.edit().putString("token", v).apply()
    var deviceName: String
        get() = p.getString("device_name", "") ?: ""
        set(v) = p.edit().putString("device_name", v).apply()
    /** Alias the administrator set on the server ("" = none). */
    var alias: String
        get() = p.getString("alias", "") ?: ""
        set(v) = p.edit().putString("alias", v).apply()
    /** The user wants the gateway on (also restarts it after a reboot). */
    var enabled: Boolean
        get() = p.getBoolean("enabled", false)
        set(v) = p.edit().putBoolean("enabled", v).apply()

    var state: String
        get() = p.getString("state", "") ?: ""
        set(v) = p.edit().putString("state", v).apply()
    var lastContact: Long
        get() = p.getLong("last_contact", 0)
        set(v) = p.edit().putLong("last_contact", v).apply()
    var lastError: String
        get() = p.getString("last_error", "") ?: ""
        set(v) = p.edit().putString("last_error", v).apply()

    val paired get() = server.isNotEmpty() && token.isNotEmpty()

    /**
     * Stable key of this phone for this app (Android ID). Android 10+ does not let ordinary apps
     * read the IMEI; the Android ID survives reinstalls and updates, and changes only on a factory reset.
     */
    val deviceKey: String
        @android.annotation.SuppressLint("HardwareIds")
        get() = android.provider.Settings.Secure.getString(context.contentResolver,
            android.provider.Settings.Secure.ANDROID_ID) ?: ""

    /** Sent/failed counters per day (yyyyMMdd). */
    fun count(kind: String, day: String): Int = p.getInt("count_${kind}_$day", 0)
    fun increment(kind: String, day: String) {
        p.edit().putInt("count_${kind}_$day", count(kind, day) + 1).apply()
    }

    @Synchronized
    fun addReport(id: String, status: String, error: String) {
        val list = JSONArray(p.getString("reports", "[]"))
        list.put(JSONObject().put("id", id).put("status", status).put("error", error))
        p.edit().putString("reports", list.toString()).commit()
    }

    @Synchronized
    fun reports(): List<JSONObject> {
        val list = JSONArray(p.getString("reports", "[]"))
        return (0 until list.length()).map { list.getJSONObject(it) }
    }

    @Synchronized
    fun removeReport(r: JSONObject) {
        val list = JSONArray(p.getString("reports", "[]"))
        val out = JSONArray()
        for (i in 0 until list.length()) {
            val o = list.getJSONObject(i)
            if (!(o.getString("id") == r.getString("id") && o.getString("status") == r.getString("status"))) out.put(o)
        }
        p.edit().putString("reports", out.toString()).commit()
    }

    fun forget() {
        p.edit().remove("token").remove("reports").putBoolean("enabled", false).apply()
    }
}
