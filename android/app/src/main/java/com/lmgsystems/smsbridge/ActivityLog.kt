package com.lmgsystems.smsbridge

import android.content.Context
import org.json.JSONObject
import java.io.File

/**
 * What the gateway did, for the Activity list: one JSON object per line in a private file.
 * Numbers are masked before they get here and message text is never written. Entries older than
 * the chosen number of days are dropped.
 */
object ActivityLog {
    enum class Kind { OK, INFO, WARN, ERROR, NEUTRAL }
    data class Entry(val at: Long, val kind: Kind, val title: String, val sub: String)

    private const val MAX_ENTRIES = 500
    private val lock = Any()

    private fun file(context: Context) = File(context.applicationContext.filesDir, "activity.jsonl")

    fun add(context: Context, kind: Kind, title: String, sub: String = "") {
        synchronized(lock) {
            val line = JSONObject().put("at", System.currentTimeMillis()).put("kind", kind.name)
                .put("title", title).put("sub", sub).toString()
            file(context).appendText(line + "\n")
            prune(context)
        }
        StatusStore.changed()
    }

    /** Newest first. */
    fun recent(context: Context, limit: Int = 100): List<Entry> = synchronized(lock) {
        read(context).asReversed().take(limit)
    }

    fun clear(context: Context) {
        synchronized(lock) { file(context).delete() }
        StatusStore.changed()
    }

    private fun read(context: Context): List<Entry> {
        val f = file(context)
        if (!f.exists()) return emptyList()
        return f.readLines().mapNotNull { line ->
            try {
                val o = JSONObject(line)
                Entry(o.getLong("at"), Kind.valueOf(o.optString("kind", "INFO")), o.optString("title"), o.optString("sub"))
            } catch (e: Exception) {
                null
            }
        }
    }

    private fun prune(context: Context) {
        val keepFrom = System.currentTimeMillis() - Prefs(context).activityDays * 86_400_000L
        val all = read(context)
        val kept = all.filter { it.at >= keepFrom }.takeLast(MAX_ENTRIES)
        if (kept.size != all.size) {
            file(context).writeText(kept.joinToString("") {
                JSONObject().put("at", it.at).put("kind", it.kind.name).put("title", it.title).put("sub", it.sub).toString() + "\n"
            })
        }
    }
}
