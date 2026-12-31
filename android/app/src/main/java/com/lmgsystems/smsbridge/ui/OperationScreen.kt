package com.lmgsystems.smsbridge.ui

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Check
import androidx.compose.material.icons.filled.PlayArrow
import androidx.compose.material.icons.filled.Refresh
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowRight
import androidx.compose.material.icons.automirrored.filled.Send
import androidx.compose.material.icons.filled.Settings
import androidx.compose.material.icons.filled.Warning
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.lmgsystems.smsbridge.ActivityLog
import com.lmgsystems.smsbridge.GatewayStatus
import com.lmgsystems.smsbridge.Phase
import com.lmgsystems.smsbridge.R
import com.lmgsystems.smsbridge.phaseTitle
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/** Everything the main screen shows, read once per refresh by MainActivity. */
data class OperationModel(
    val paired: Boolean,
    val phoneName: String,
    val serverHost: String,
    val running: Boolean,
    val paused: Boolean,
    val status: GatewayStatus,
    val checks: List<Check>,
    val sent: Int, val delivered: Int, val failed: Int,
    val usedDay: Int?, val limitDay: Int?, val limitsText: String,
    val activity: List<ActivityLog.Entry>,
    val activityDays: Int,
    val now: Long,
)

data class Check(val label: String, val value: String, val sub: String, val color: Color)

@OptIn(androidx.compose.material3.ExperimentalMaterial3Api::class)
@Composable
fun OperationScreen(
    m: OperationModel,
    onSettings: () -> Unit,
    onPauseToggle: () -> Unit,
    onStart: () -> Unit,
    onCheckNow: () -> Unit,
    onActivity: () -> Unit,
) {
    Column(Modifier.fillMaxSize().background(MaterialTheme.colorScheme.background)) {
        Row(Modifier.fillMaxWidth().padding(start = 20.dp, end = 8.dp, top = 12.dp, bottom = 4.dp),
            verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text("LMG-smsBridge", fontSize = 22.sp, fontWeight = FontWeight.Medium)
                if (m.phoneName.isNotEmpty()) {
                    Text(m.phoneName, fontSize = 13.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
            IconButton(onClick = onSettings, modifier = Modifier.size(48.dp)) {
                Icon(Icons.Default.Settings, contentDescription = "Settings")
            }
        }
        // Pull down at the top = Check now; the spinner stays until the server answers (at most 4 s).
        var refreshing by androidx.compose.runtime.remember { androidx.compose.runtime.mutableStateOf(false) }
        androidx.compose.runtime.LaunchedEffect(m.status.lastContact) { refreshing = false }
        androidx.compose.runtime.LaunchedEffect(refreshing) {
            if (refreshing) { kotlinx.coroutines.delay(4000); refreshing = false }
        }
        androidx.compose.material3.pulltorefresh.PullToRefreshBox(
            isRefreshing = refreshing,
            onRefresh = { if (m.paired && m.running && !m.paused) { refreshing = true; onCheckNow() } },
            modifier = Modifier.fillMaxSize(),
        ) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(start = 16.dp, end = 16.dp, top = 8.dp, bottom = 24.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp),
        ) {
            if (!m.paired) {
                item { NotPairedCard(onSettings) }
                return@LazyColumn
            }
            item { StatusCard(m, onPauseToggle, onStart, onCheckNow) }
            val msg = m.status.message
            if (msg != null && (m.status.phase == Phase.SENDING || m.now - msg.at < 5 * 60_000)) {
                item { MessageCard(m) }
            }
            item { ChecksGrid(m.checks) }
            item { TodayCard(m) }
            item { ActivityLink(m, onActivity) }
        }
        }
    }
}

@Composable
private fun NotPairedCard(onSettings: () -> Unit) {
    val t = toneOf(Phase.NO_NETWORK)
    Card(shape = RoundedCornerShape(24.dp), colors = CardDefaults.cardColors(containerColor = t.bg, contentColor = t.fg)) {
        Column(Modifier.padding(20.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
            Text("Not paired", fontSize = 26.sp, fontWeight = FontWeight.Medium)
            Text("Connect this phone to your LMG-smsBridge server with a pairing code from the server's admin page.",
                fontSize = 14.sp, lineHeight = 20.sp)
            Button(onClick = onSettings, colors = ButtonDefaults.buttonColors(containerColor = t.button, contentColor = t.onButton)) {
                Text("Pair this phone")
            }
        }
    }
}

@Composable
private fun StatusCard(m: OperationModel, onPauseToggle: () -> Unit, onStart: () -> Unit, onCheckNow: () -> Unit) {
    val s = m.status
    val phase = if (!m.running) Phase.STOPPED else s.phase
    val t = toneOf(phase)
    val time = SimpleDateFormat("HH:mm", Locale.US)
    val detail = when (phase) {
        Phase.STOPPED -> "The gateway is off: it does not ask for messages"
        Phase.STARTING -> "Connecting to the server…"
        Phase.ONLINE -> "Waiting for messages · asks the server every few seconds"
        Phase.SENDING -> "A message is on its way to the operator"
        Phase.PAUSED -> "Not asking for messages until you resume"
        Phase.NO_NETWORK -> "No signal or airplane mode — messages wait on the server"
        Phase.SERVER_UNREACHABLE -> "No answer from the server" + retryIn(s.nextTryAt, m.now)
        Phase.SERVER_ERROR -> "The server answered with an error" + retryIn(s.nextTryAt, m.now)
        Phase.SUSPENDED -> "The administrator suspended this phone on the server"
        Phase.LOCKED -> "Too many failed attempts from this address" + retryIn(s.nextTryAt, m.now)
    }
    val since = when (phase) {
        Phase.ONLINE, Phase.SENDING -> "Online since " + time.format(Date(s.since))
        Phase.STOPPED -> ""
        else -> "Since " + time.format(Date(s.since)) + " · " + ago(s.since, m.now, suffix = false)
    }
    Card(shape = RoundedCornerShape(24.dp), colors = CardDefaults.cardColors(containerColor = t.bg, contentColor = t.fg),
        modifier = Modifier.semantics { contentDescription = "Gateway status: " + phaseTitle(phase) }) {
        Column(Modifier.padding(20.dp), verticalArrangement = Arrangement.spacedBy(14.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(14.dp)) {
                Box(Modifier.size(52.dp).clip(CircleShape).background(t.iconBg), contentAlignment = Alignment.Center) {
                    when (phase) {
                        Phase.ONLINE -> Icon(Icons.Default.Check, null, Modifier.size(28.dp))
                        Phase.SENDING, Phase.STARTING -> Icon(Icons.AutoMirrored.Filled.Send, null, Modifier.size(24.dp))
                        Phase.PAUSED, Phase.STOPPED -> Icon(painterResource(R.drawable.ic_pause), null, Modifier.size(24.dp))
                        else -> Icon(Icons.Default.Warning, null, Modifier.size(26.dp))
                    }
                }
                Column(verticalArrangement = Arrangement.spacedBy(2.dp)) {
                    Text(phaseTitle(phase), fontSize = 26.sp, lineHeight = 32.sp, fontWeight = FontWeight.Medium)
                    Text(detail, fontSize = 14.sp, lineHeight = 20.sp, color = t.fg.copy(alpha = .85f))
                }
            }
            Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
                Text("Server ${m.serverHost} · last contact " + (if (s.lastContact == 0L) "—" else ago(s.lastContact, m.now)),
                    fontSize = 13.sp, color = t.fg.copy(alpha = .85f))
                if (since.isNotEmpty()) Text(since, fontSize = 13.sp, color = t.fg.copy(alpha = .85f))
            }
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                val colors = ButtonDefaults.buttonColors(containerColor = t.button, contentColor = t.onButton)
                when {
                    !m.running -> Button(onClick = onStart, colors = colors) {
                        Icon(Icons.Default.PlayArrow, null, Modifier.size(18.dp)); Spacer(Modifier.width(8.dp)); Text("Start")
                    }
                    m.paused -> Button(onClick = onPauseToggle, colors = colors) {
                        Icon(Icons.Default.PlayArrow, null, Modifier.size(18.dp)); Spacer(Modifier.width(8.dp)); Text("Resume")
                    }
                    else -> Button(onClick = onPauseToggle, colors = colors) {
                        Icon(painterResource(R.drawable.ic_pause), null, Modifier.size(18.dp)); Spacer(Modifier.width(8.dp)); Text("Pause")
                    }
                }
                if (m.running && !m.paused) {
                    OutlinedButton(onClick = onCheckNow, colors = ButtonDefaults.outlinedButtonColors(contentColor = t.fg)) {
                        Icon(Icons.Default.Refresh, null, Modifier.size(18.dp)); Spacer(Modifier.width(8.dp)); Text("Check now")
                    }
                }
            }
        }
    }
}

@Composable
private fun MessageCard(m: OperationModel) {
    val msg = m.status.message ?: return
    val inProgress = m.status.phase == Phase.SENDING
    Panel {
        Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
            Text(if (inProgress) "Sending now" else "Last message", fontSize = 16.sp, fontWeight = FontWeight.Medium,
                modifier = Modifier.weight(1f))
            Text(msg.masked, fontSize = 13.sp, fontFamily = FontFamily.Monospace, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        Spacer(Modifier.height(12.dp))
        Row(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
            listOf("Received", "Sent to operator", "Delivered", "Reported").forEachIndexed { i, label ->
                val done = msg.step > i
                val color = when {
                    msg.failed && i == msg.step - 1 -> Bad
                    done -> MaterialTheme.colorScheme.primary
                    else -> MaterialTheme.colorScheme.surfaceVariant
                }
                Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                    Box(Modifier.fillMaxWidth().height(4.dp).clip(RoundedCornerShape(2.dp)).background(color))
                    Text(label, fontSize = 12.sp, lineHeight = 16.sp,
                        color = if (done) MaterialTheme.colorScheme.onSurface else MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
        }
        if (msg.client.isNotEmpty()) {
            Spacer(Modifier.height(8.dp))
            Text("client ${msg.client}", fontSize = 12.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
    }
}

@Composable
private fun ChecksGrid(checks: List<Check>) {
    Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
        checks.chunked(2).forEach { row ->
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                row.forEach { c ->
                    Card(Modifier.weight(1f), shape = RoundedCornerShape(18.dp), border = cardBorder(),
                        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surfaceContainer)) {
                        Column(Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                            Row(verticalAlignment = Alignment.CenterVertically) {
                                Text(c.label, fontSize = 13.sp, fontWeight = FontWeight.Medium,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.weight(1f))
                                Box(Modifier.size(10.dp).clip(CircleShape).background(c.color))
                            }
                            Text(c.value, fontSize = 15.sp, fontWeight = FontWeight.Medium)
                            Text(c.sub, fontSize = 12.sp, lineHeight = 16.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
                        }
                    }
                }
                if (row.size == 1) Spacer(Modifier.weight(1f))
            }
        }
    }
}

@Composable
private fun TodayCard(m: OperationModel) {
    Panel {
        // The bar is the server's count (SMS parts in the last 24 hours, what its daily limit uses);
        // the counters below are this phone's own, for today's calendar day.
        val used = m.usedDay
        val limit = m.limitDay
        if (used != null) {
            Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.Bottom) {
                Text("Last 24 h", fontSize = 16.sp, fontWeight = FontWeight.Medium, modifier = Modifier.weight(1f))
                Text(if (limit != null && limit > 0) "$used / $limit SMS" else "$used SMS · no daily limit",
                    fontSize = 14.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            if (limit != null && limit > 0) {
                Spacer(Modifier.height(12.dp))
                val share = (used.toFloat() / limit).coerceIn(0f, 1f)
                LinearProgressIndicator(progress = { share }, modifier = Modifier.fillMaxWidth().height(8.dp).clip(RoundedCornerShape(4.dp)),
                    color = if (share >= .9f) Bad else MaterialTheme.colorScheme.primary,
                    trackColor = MaterialTheme.colorScheme.surfaceVariant, drawStopIndicator = {})
            }
            Spacer(Modifier.height(16.dp))
        }
        Text("Today", fontSize = if (used != null) 13.sp else 16.sp, fontWeight = FontWeight.Medium,
            color = if (used != null) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.onSurface)
        Spacer(Modifier.height(4.dp))
        Row {
            Count(m.sent, "Sent", Modifier.weight(1f))
            Count(m.delivered, "Delivered", Modifier.weight(1f))
            Count(m.failed, "Failed", Modifier.weight(1f), if (m.failed > 0) Bad else null)
        }
        if (m.limitsText.isNotEmpty()) {
            Spacer(Modifier.height(12.dp))
            Text(m.limitsText, fontSize = 12.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
    }
}

@Composable
private fun Count(n: Int, label: String, modifier: Modifier, color: Color? = null) {
    Column(modifier) {
        Text("$n", fontSize = 22.sp, fontWeight = FontWeight.Medium, color = color ?: MaterialTheme.colorScheme.onSurface)
        Text(label, fontSize = 12.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

/** On the main screen: the three latest events, live; tapping the card opens the Activity page. */
@Composable
private fun ActivityLink(m: OperationModel, onActivity: () -> Unit) {
    Card(onClick = onActivity, modifier = Modifier.fillMaxWidth(), shape = RoundedCornerShape(20.dp), border = cardBorder(),
        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surfaceContainer)) {
        Column(Modifier.padding(start = 16.dp, end = 8.dp, top = 14.dp, bottom = 14.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text("Activity", fontSize = 16.sp, fontWeight = FontWeight.Medium, modifier = Modifier.weight(1f))
                Text(if (m.activity.isEmpty()) "nothing yet" else "${m.activity.size}${if (m.activity.size >= 100) "+" else ""} events",
                    fontSize = 12.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
                Icon(Icons.AutoMirrored.Filled.KeyboardArrowRight, contentDescription = "Open activity",
                    tint = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            m.activity.take(3).forEach { e -> Box(Modifier.padding(end = 8.dp)) { EventLine(e, m.now) } }
        }
    }
}

/** The Activity page: the connection to the server on top, then the gateway's log, Live or Static. */
@Composable
fun ActivityScreen(m: OperationModel, entries: List<ActivityLog.Entry>, live: Boolean, onLive: (Boolean) -> Unit, onBack: () -> Unit) {
    // Static keeps the list as it was when it was frozen; the connection card stays live.
    var frozen by androidx.compose.runtime.remember { androidx.compose.runtime.mutableStateOf<List<ActivityLog.Entry>?>(null) }
    androidx.compose.runtime.LaunchedEffect(live) { frozen = if (live) null else entries }
    val shown = if (live) entries else frozen ?: entries
    Column(Modifier.fillMaxSize().background(MaterialTheme.colorScheme.background)) {
        Row(Modifier.fillMaxWidth().padding(start = 4.dp, end = 16.dp, top = 12.dp, bottom = 4.dp), verticalAlignment = Alignment.CenterVertically) {
            IconButton(onClick = onBack, modifier = Modifier.size(48.dp)) {
                Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back")
            }
            Column(Modifier.weight(1f)) {
                Text("Activity", fontSize = 22.sp, fontWeight = FontWeight.Medium)
                Text("last ${m.activityDays} day${if (m.activityDays == 1) "" else "s"} · no message text kept", fontSize = 12.sp,
                    color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            LiveToggle(live, onLive)
        }
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(start = 16.dp, end = 16.dp, top = 8.dp, bottom = 24.dp),
            verticalArrangement = Arrangement.spacedBy(8.dp),
        ) {
            item { ConnectionCard(m) }
            if (!live && entries.size > shown.size) {
                item {
                    val n = entries.size - shown.size
                    Text("$n new event${if (n == 1) "" else "s"} since it was frozen · switch to Live to see them",
                        fontSize = 12.sp, color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.padding(horizontal = 4.dp))
                }
            }
            if (shown.isEmpty()) {
                item { Panel { Text("Nothing yet.", color = MaterialTheme.colorScheme.onSurfaceVariant, fontSize = 14.sp) } }
            }
            items(shown) { e -> ActivityRow(e, m.now) }
        }
    }
}

/** "● Live" / "❚❚ Static", the same words as the server's latest messages. */
@Composable
private fun LiveToggle(live: Boolean, onLive: (Boolean) -> Unit) {
    val colors = if (live) ButtonDefaults.outlinedButtonColors(containerColor = MaterialTheme.colorScheme.primaryContainer,
        contentColor = MaterialTheme.colorScheme.onPrimaryContainer)
        else ButtonDefaults.outlinedButtonColors(contentColor = MaterialTheme.colorScheme.onSurfaceVariant)
    OutlinedButton(onClick = { onLive(!live) }, colors = colors, contentPadding = PaddingValues(horizontal = 14.dp, vertical = 4.dp),
        modifier = Modifier.height(34.dp).semantics { contentDescription = if (live) "Live: the list updates by itself" else "Static: the list stays as it is" }) {
        Text(if (live) "● Live" else "❚❚ Static", fontSize = 13.sp)
    }
}

/** A small card with the state of the connection to the server, always live. */
@Composable
private fun ConnectionCard(m: OperationModel) {
    val s = m.status
    val phase = if (!m.running) Phase.STOPPED else s.phase
    val t = toneOf(phase)
    val parts = mutableListOf("Server ${m.serverHost}", "last contact " + (if (s.lastContact == 0L) "—" else ago(s.lastContact, m.now)))
    if (s.latencyMs >= 0 && s.lastContact != 0L && phase != Phase.SERVER_UNREACHABLE) parts.add("${s.latencyMs} ms")
    Card(shape = RoundedCornerShape(16.dp), colors = CardDefaults.cardColors(containerColor = t.bg, contentColor = t.fg),
        modifier = Modifier.fillMaxWidth().semantics { contentDescription = "Connection: " + phaseTitle(phase) }) {
        Row(Modifier.padding(horizontal = 14.dp, vertical = 10.dp), verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(12.dp)) {
            Box(Modifier.size(32.dp).clip(CircleShape).background(t.iconBg), contentAlignment = Alignment.Center) {
                when (phase) {
                    Phase.ONLINE -> Icon(Icons.Default.Check, null, Modifier.size(18.dp))
                    Phase.SENDING, Phase.STARTING -> Icon(Icons.AutoMirrored.Filled.Send, null, Modifier.size(16.dp))
                    Phase.PAUSED, Phase.STOPPED -> Icon(painterResource(R.drawable.ic_pause), null, Modifier.size(16.dp))
                    else -> Icon(Icons.Default.Warning, null, Modifier.size(18.dp))
                }
            }
            Column {
                Text(phaseTitle(phase), fontSize = 16.sp, fontWeight = FontWeight.Medium)
                Text(parts.joinToString(" · "), fontSize = 12.sp, lineHeight = 16.sp, color = t.fg.copy(alpha = .85f))
            }
        }
    }
}

/** One event: time, coloured dot, title and detail. */
@Composable
private fun EventLine(e: ActivityLog.Entry, now: Long) {
    Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(12.dp)) {
        Text(timeOf(e.at, now), fontSize = 12.sp, fontFamily = FontFamily.Monospace,
            color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.width(40.dp).padding(top = 2.dp))
        Box(Modifier.padding(top = 6.dp).size(8.dp).clip(CircleShape).background(kindColor(e.kind)))
        Column(verticalArrangement = Arrangement.spacedBy(2.dp)) {
            Text(e.title, fontSize = 14.sp, lineHeight = 20.sp)
            if (e.sub.isNotEmpty()) Text(e.sub, fontSize = 12.sp, lineHeight = 16.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
    }
}

private fun timeOf(at: Long, now: Long): String {
    val sameDay = now - at < 20 * 3600_000 && SimpleDateFormat("yyyyMMdd", Locale.US).let { it.format(Date(at)) == it.format(Date(now)) }
    return SimpleDateFormat(if (sameDay) "HH:mm" else "dd/MM", Locale.US).format(Date(at))
}

@Composable
private fun ActivityRow(e: ActivityLog.Entry, now: Long) {
    Card(shape = RoundedCornerShape(16.dp), border = cardBorder(),
        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surfaceContainer)) {
        Box(Modifier.padding(horizontal = 14.dp, vertical = 10.dp)) { EventLine(e, now) }
    }
}

/** A white rounded card with padding, the building block of both screens. */
@Composable
fun Panel(modifier: Modifier = Modifier, padding: Int = 16, content: @Composable () -> Unit) {
    Card(modifier.fillMaxWidth(), shape = RoundedCornerShape(20.dp), border = cardBorder(),
        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surfaceContainer)) {
        Column(Modifier.padding(padding.dp)) { content() }
    }
}

@Composable
fun Divider() = HorizontalDivider(color = MaterialTheme.colorScheme.outlineVariant)

fun ago(at: Long, now: Long, suffix: Boolean = true): String {
    val s = ((now - at) / 1000).coerceAtLeast(0)
    val text = when {
        s < 60 -> "$s s"
        s < 3600 -> "${s / 60} min"
        s < 86400 -> "${s / 3600} h"
        else -> "${s / 86400} d"
    }
    return if (suffix) "$text ago" else text
}

private fun retryIn(at: Long, now: Long): String {
    val s = (at - now) / 1000
    return if (at > 0 && s > 0) " · trying again in $s s" else ""
}
