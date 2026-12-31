package com.lmgsystems.smsbridge

import org.json.JSONObject
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URI
import java.net.URL

/** Error answer from the server; [retryAfter] is the wait it asked for, in seconds (0 = none). */
class ApiException(val code: Int, message: String, val retryAfter: Int = 0) : IOException(message)

/**
 * The bridge server's device API (docs/protocol.md §3).
 * An http:// address is used as typed only for a server on the local network (tests); any other goes
 * over HTTPS from the first request, so the pairing code, the token and the SMS never travel in clear.
 * [server] may also change from http:// to https:// when a local server redirects there; callers save it.
 */
class Api(server: String, private val token: String = "") {

    var server: String = secure(server)
        private set

    companion object {
        /** The address the app connects to: http:// becomes https:// unless the host is on the local network. */
        fun secure(address: String): String {
            val a = address.trim().trimEnd('/')
            if (!a.startsWith("http://", ignoreCase = true)) return a
            val host = try { URI(a).host ?: "" } catch (e: Exception) { "" }
            return if (isLocal(host)) a else "https://" + a.substring(7)
        }

        /** localhost, *.local, *.home.arpa and private or link-local IPv4 addresses. */
        fun isLocal(host: String): Boolean {
            val h = host.lowercase().trim('[', ']')
            if (h == "localhost" || h.endsWith(".localhost") || h.endsWith(".local") || h.endsWith(".home.arpa")) return true
            val o = h.split('.')
            if (o.size != 4) return false
            val n = o.map { it.toIntOrNull()?.takeIf { v -> v in 0..255 } ?: return false }
            return n[0] == 10 || n[0] == 127 || (n[0] == 192 && n[1] == 168) || (n[0] == 172 && n[1] in 16..31)
                || (n[0] == 169 && n[1] == 254)
        }
    }

    fun pair(code: String, name: String, deviceKey: String): JSONObject =
        post("/device/v1/pair", JSONObject().put("code", code).put("name", name).put("device_key", deviceKey)
            .put("app_version", BuildConfig.VERSION_NAME))

    /** Reports the phone's name and app version; the answer carries the administrator's alias. */
    fun hello(name: String, deviceKey: String, paused: Boolean? = null): JSONObject =
        post("/device/v1/hello", JSONObject().put("name", name).put("device_key", deviceKey)
            .put("app_version", BuildConfig.VERSION_NAME).apply { if (paused != null) put("paused", paused) })

    /** Asks for the next message; also tells the server the battery and the mobile network. */
    fun next(info: String, network: JSONObject?): JSONObject =
        post("/device/v1/next", JSONObject().put("app_version", BuildConfig.VERSION_NAME).put("info", info)
            .apply { if (network != null) put("network", network) })

    /** Forwards up to 50 received SMS; the answer lists the ids the server now has ("accepted"). */
    fun inbound(messages: org.json.JSONArray): JSONObject =
        post("/device/v1/inbound", JSONObject().put("messages", messages))

    fun report(id: String, status: String, error: String): JSONObject =
        post("/device/v1/messages/$id/status", JSONObject().put("status", status).put("error", error))

    private fun post(path: String, body: JSONObject, upgraded: Boolean = false): JSONObject {
        val conn = URL(server + path).openConnection() as HttpURLConnection
        conn.instanceFollowRedirects = false
        try {
            conn.requestMethod = "POST"
            conn.connectTimeout = 15_000
            conn.readTimeout = 20_000
            conn.doOutput = true
            conn.setRequestProperty("Content-Type", "application/json")
            conn.setRequestProperty("Accept", "application/json")
            conn.setRequestProperty("User-Agent", "lmg-smsbridge-android/${BuildConfig.VERSION_NAME}")
            if (token.isNotEmpty()) conn.setRequestProperty("Authorization", "Bearer $token")
            conn.outputStream.use { it.write(body.toString().toByteArray()) }
            val code = conn.responseCode
            if (code in 300..399) {
                val location = conn.getHeaderField("Location") ?: ""
                val secure = server.replaceFirst("http://", "https://")
                // The same address over HTTPS: switch to it (once) and keep it.
                if (!upgraded && server.startsWith("http://") && location == secure + path) {
                    server = secure
                    return post(path, body, true)
                }
                throw ApiException(code, "the server redirects to $location — check the server address")
            }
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
