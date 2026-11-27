package net.lgsystems.smsbridge

import org.json.JSONObject
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL

/** Error answer from the server; [retryAfter] is the wait it asked for, in seconds (0 = none). */
class ApiException(val code: Int, message: String, val retryAfter: Int = 0) : IOException(message)

/** The bridge server's device API (docs/protocol.md §3). */
class Api(private val server: String, private val token: String = "") {

    fun pair(code: String, name: String, deviceKey: String): JSONObject =
        post("/device/v1/pair", JSONObject().put("code", code).put("name", name).put("device_key", deviceKey)
            .put("app_version", BuildConfig.VERSION_NAME))

    /** Reports the phone's name and app version; the answer carries the administrator's alias. */
    fun hello(name: String, deviceKey: String): JSONObject =
        post("/device/v1/hello", JSONObject().put("name", name).put("device_key", deviceKey)
            .put("app_version", BuildConfig.VERSION_NAME))

    fun next(info: String): JSONObject =
        post("/device/v1/next", JSONObject().put("app_version", BuildConfig.VERSION_NAME).put("info", info))

    fun report(id: String, status: String, error: String): JSONObject =
        post("/device/v1/messages/$id/status", JSONObject().put("status", status).put("error", error))

    private fun post(path: String, body: JSONObject): JSONObject {
        val conn = URL(server + path).openConnection() as HttpURLConnection
        try {
            conn.requestMethod = "POST"
            conn.connectTimeout = 15_000
            conn.readTimeout = 20_000
            conn.doOutput = true
            conn.setRequestProperty("Content-Type", "application/json")
            conn.setRequestProperty("Accept", "application/json")
            conn.setRequestProperty("User-Agent", "lg-smsbridge-android/${BuildConfig.VERSION_NAME}")
            if (token.isNotEmpty()) conn.setRequestProperty("Authorization", "Bearer $token")
            conn.outputStream.use { it.write(body.toString().toByteArray()) }
            val code = conn.responseCode
            val stream = if (code in 200..299) conn.inputStream else conn.errorStream
            val text = stream?.bufferedReader()?.use { it.readText() } ?: ""
            val json = try { JSONObject(text) } catch (e: Exception) { JSONObject() }
            if (code !in 200..299) throw ApiException(code, json.optString("error", "HTTP $code"), json.optInt("retry_after", 0))
            return json
        } finally {
            conn.disconnect()
        }
    }
}
