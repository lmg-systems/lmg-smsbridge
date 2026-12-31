package com.lmgsystems.smsbridge

import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update

/** What the gateway is doing, as the main screen and the notification show it. */
enum class Phase { STOPPED, STARTING, ONLINE, SENDING, PAUSED, NO_NETWORK, SERVER_UNREACHABLE, SERVER_ERROR, SUSPENDED, LOCKED }

/** Steps of one message: received from the server, sent to the operator, delivered, reported back. */
data class MessageProgress(
    val masked: String,
    val client: String,
    val step: Int,            // 1 received, 2 sent to operator, 3 delivered, 4 reported
    val failed: Boolean = false,
    val at: Long = System.currentTimeMillis(),
)

data class GatewayStatus(
    val phase: Phase = Phase.STOPPED,
    val since: Long = System.currentTimeMillis(),
    val detail: String = "",
    val lastContact: Long = 0,
    val latencyMs: Long = -1,
    val nextTryAt: Long = 0,
    val message: MessageProgress? = null,
)

/** Shared by the service (writes) and the screens (read); the process keeps one copy. */
object StatusStore {
    private val state = MutableStateFlow(GatewayStatus())
    val status: StateFlow<GatewayStatus> = state

    /** Bumped when the activity list or the counters change, so the screens reload them. */
    private val changes = MutableStateFlow(0)
    val activityVersion: StateFlow<Int> = changes

    fun set(phase: Phase, detail: String = "", nextTryAt: Long = 0) = state.update {
        it.copy(phase = phase, since = if (it.phase == phase) it.since else System.currentTimeMillis(),
            detail = detail, nextTryAt = nextTryAt)
    }

    fun contact(latencyMs: Long) = state.update { it.copy(lastContact = System.currentTimeMillis(), latencyMs = latencyMs) }

    fun message(m: MessageProgress?) = state.update { it.copy(message = m) }

    fun step(id: String?, step: Int, failed: Boolean = false) = state.update {
        val m = it.message ?: return@update it
        if (step < m.step && !failed) it else it.copy(message = m.copy(step = step, failed = failed || m.failed, at = System.currentTimeMillis()))
    }

    fun changed() = changes.update { it + 1 }
}

/** "+351 912 345 678" → "+351 ••• ••• 678": enough to recognise it, not to read it. */
fun maskNumber(n: String): String {
    val d = n.filter { it.isDigit() }
    if (d.length < 6) return "•••"
    val cc = if (n.startsWith("+") && d.length > 9) "+" + d.dropLast(9) + " " else ""
    return cc + "••• ••• " + d.takeLast(3)
}
