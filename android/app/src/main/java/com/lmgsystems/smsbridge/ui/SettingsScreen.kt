package com.lmgsystems.smsbridge.ui

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.filled.ArrowDropDown
import androidx.compose.material.icons.filled.Check
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.TextRange
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.TextFieldValue
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp

/** One requirement in "What the phone needs", with the button that fixes it when it is missing. */
data class Need(val ok: Boolean, val label: String, val sub: String, val action: String = "", val onFix: () -> Unit = {})

data class SettingsModel(
    val server: String,
    val phoneName: String,
    val alias: String,
    val startOnBoot: Boolean,
    val countsInNotification: Boolean,
    val keepScreenOn: Boolean,
    val forwardInbound: Boolean,
    /** "3 forwarded today · 1 waiting", or why forwarding does not happen. */
    val inboundNote: String,
    val needs: List<Need>,
    val activityDays: Int,
    val appVersion: String,
    val serverVersion: String,
    val deviceKey: String,
    /** Clients this phone serves (name to username), as the server last listed them; null = not known yet. */
    val clients: List<Pair<String, String>>?,
)

@Composable
fun SettingsScreen(
    m: SettingsModel,
    onBack: () -> Unit,
    onSaveName: (String, (String?) -> Unit) -> Unit,
    onUnpair: () -> Unit,
    onStartOnBoot: (Boolean) -> Unit,
    onCounts: (Boolean) -> Unit,
    onForwardInbound: (Boolean) -> Unit,
    onKeepScreenOn: (Boolean) -> Unit,
    onActivityDays: (Int) -> Unit,
    onClearActivity: () -> Unit,
    onOpenSite: () -> Unit,
    onQuit: () -> Unit,
) {
    var confirmUnpair by remember { mutableStateOf(false) }
    var confirmQuit by remember { mutableStateOf(false) }
    var confirmClear by remember { mutableStateOf(false) }
    Screen("Settings", onBack) {
        Section("Server")
        Panel {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Badge(true, size = 40)
                Spacer(Modifier.size(12.dp))
                Column {
                    Text("Paired", fontSize = 16.sp, fontWeight = FontWeight.Medium)
                    Text(m.server, fontSize = 13.sp, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1)
                }
            }
            if (m.server.startsWith("http://")) {
                Spacer(Modifier.height(10.dp))
                Text("Connection without HTTPS: use it only for tests on a local network.", fontSize = 13.sp, color = Warn)
            }
            Spacer(Modifier.height(14.dp))
            var name by remember(m.phoneName) { mutableStateOf(m.phoneName) }
            var nameNote by remember { mutableStateOf("") }
            OutlinedTextField(value = name, onValueChange = { name = it; nameNote = "" }, label = { Text("Phone name") },
                singleLine = true, modifier = Modifier.fillMaxWidth(),
                keyboardOptions = KeyboardOptions(imeAction = ImeAction.Done))
            Spacer(Modifier.height(6.dp))
            Text(nameNote.ifEmpty {
                "Name shown on the server." +
                    if (m.alias.isNotEmpty()) "\nThe administrator set an alias for this phone:\n“${m.alias}”" else ""
            }, fontSize = 12.sp, lineHeight = 16.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
            Row(Modifier.fillMaxWidth().padding(top = 4.dp), horizontalArrangement = Arrangement.End) {
                if (name.trim() != m.phoneName && name.isNotBlank()) {
                    TextButton(onClick = {
                        nameNote = "Saving…"
                        onSaveName(name.trim()) { error -> nameNote = error?.let { "Could not save: $it" } ?: "Saved on the server." }
                    }) { Text("Save name") }
                }
                TextButton(onClick = { confirmUnpair = true }) { Text("Unpair this phone", color = MaterialTheme.colorScheme.error) }
            }
        }

        Section("Clients served")
        Panel(padding = 0) {
            val clients = m.clients
            when {
                clients == null -> Text("Shown after the next contact with the server.", fontSize = 14.sp,
                    color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.padding(16.dp))
                clients.isEmpty() -> Text("No client: this phone gets no messages. On the server, check the phone's Clients and each client's Phones.",
                    fontSize = 14.sp, lineHeight = 20.sp, color = Warn, modifier = Modifier.padding(16.dp))
                else -> clients.forEachIndexed { i, (name, user) ->
                    if (i > 0) Divider()
                    Row(Modifier.fillMaxWidth().heightIn(min = 52.dp).padding(horizontal = 16.dp, vertical = 10.dp),
                        verticalAlignment = Alignment.CenterVertically) {
                        Text(name, fontSize = 16.sp, modifier = Modifier.weight(1f))
                        Text(user, fontSize = 13.sp, fontFamily = FontFamily.Monospace, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                }
            }
        }
        Text("Clients whose messages this phone may send, as set on the server.", fontSize = 12.sp,
            color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.padding(start = 4.dp))

        Section("Gateway")
        Panel(padding = 0) {
            SwitchRow("Start with the phone", "Turns the gateway on after a restart", m.startOnBoot, onStartOnBoot)
            Divider()
            SwitchRow("Counts in the notification", "e.g. “Online · 12 sent today”", m.countsInNotification, onCounts)
            Divider()
            SwitchRow("Forward incoming SMS", m.inboundNote, m.forwardInbound, onForwardInbound)
            Divider()
            SwitchRow("Keep the screen on while charging", "Only while this app is open; useful on a dedicated phone",
                m.keepScreenOn, onKeepScreenOn)
        }

        Section("What the phone needs")
        Panel(padding = 0) {
            m.needs.forEachIndexed { i, n ->
                if (i > 0) Divider()
                Row(Modifier.fillMaxWidth().heightIn(min = 56.dp).padding(horizontal = 16.dp, vertical = 12.dp),
                    verticalAlignment = Alignment.CenterVertically) {
                    Badge(n.ok, size = 24)
                    Spacer(Modifier.size(16.dp))
                    Column(Modifier.weight(1f)) {
                        Text(n.label, fontSize = 16.sp)
                        Text(n.sub, fontSize = 13.sp, lineHeight = 18.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                    if (!n.ok && n.action.isNotEmpty()) TextButton(onClick = n.onFix) { Text(n.action) }
                }
            }
        }

        Section("Activity")
        Panel(padding = 0) {
            Row(Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 12.dp), verticalAlignment = Alignment.CenterVertically) {
                Column(Modifier.weight(1f)) {
                    Text("Keep activity for", fontSize = 16.sp)
                    Text("Numbers are masked; message text is never kept", fontSize = 13.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
                var open by remember { mutableStateOf(false) }
                Box {
                    OutlinedButton(onClick = { open = true }) {
                        Text("${m.activityDays} day${if (m.activityDays == 1) "" else "s"}")
                        Icon(Icons.Default.ArrowDropDown, null)
                    }
                    DropdownMenu(expanded = open, onDismissRequest = { open = false }) {
                        listOf(1, 7, 30).forEach { d ->
                            DropdownMenuItem(text = { Text("$d day${if (d == 1) "" else "s"}") }, onClick = { open = false; onActivityDays(d) })
                        }
                    }
                }
            }
            Divider()
            Row(Modifier.fillMaxWidth().padding(horizontal = 8.dp, vertical = 4.dp), horizontalArrangement = Arrangement.End) {
                TextButton(onClick = { confirmClear = true }) { Text("Clear activity") }
            }
        }

        Section("About")
        Panel(padding = 0) {
            InfoRow("App version", m.appVersion)
            Divider()
            InfoRow("Server version", m.serverVersion.ifEmpty { "—" })
            Divider()
            InfoRow("Device key", m.deviceKey, mono = true)
            Divider()
            TextButton(onClick = onOpenSite, modifier = Modifier.padding(horizontal = 4.dp, vertical = 4.dp)) {
                Text("LMG-Systems · open source")
            }
            Divider()
            TextButton(onClick = { confirmQuit = true }, modifier = Modifier.padding(horizontal = 4.dp, vertical = 4.dp)) {
                Text("Stop the gateway and quit", color = MaterialTheme.colorScheme.error)
            }
        }
    }
    if (confirmQuit) {
        AlertDialog(onDismissRequest = { confirmQuit = false }, title = { Text("Stop the gateway and quit?") },
            text = { Text("The gateway service stops, including in the background, and the app closes. " +
                "This phone stops asking the server for messages: they wait on the server, or go through another phone if there is one. " +
                "It does not start again by itself, not even when the phone restarts, until you open the app and tap Start. " +
                "The pairing and the settings are kept.") },
            confirmButton = { TextButton(onClick = { confirmQuit = false; onQuit() }) { Text("Stop and quit", color = MaterialTheme.colorScheme.error) } },
            dismissButton = { TextButton(onClick = { confirmQuit = false }) { Text("Cancel") } })
    }
    if (confirmUnpair) {
        AlertDialog(onDismissRequest = { confirmUnpair = false }, title = { Text("Unpair this phone?") },
            text = { Text("It disconnects from the server and stops sending. A new pairing code is needed to connect it again.") },
            confirmButton = { TextButton(onClick = { confirmUnpair = false; onUnpair() }) { Text("Unpair", color = MaterialTheme.colorScheme.error) } },
            dismissButton = { TextButton(onClick = { confirmUnpair = false }) { Text("Cancel") } })
    }
    if (confirmClear) {
        AlertDialog(onDismissRequest = { confirmClear = false }, title = { Text("Clear the activity?") },
            text = { Text("The list on the main screen starts empty. Messages and counters on the server are not affected.") },
            confirmButton = { TextButton(onClick = { confirmClear = false; onClearActivity() }) { Text("Clear") } },
            dismissButton = { TextButton(onClick = { confirmClear = false }) { Text("Cancel") } })
    }
}

/** Settings before pairing: server address, pairing code (formatted as typed) and phone name. */
@Composable
fun PairingScreen(
    defaultServer: String,
    defaultName: String,
    onBack: () -> Unit,
    onPair: (server: String, code: String, name: String, (String?) -> Unit) -> Unit,
) {
    var server by remember { mutableStateOf(defaultServer) }
    var code by remember { mutableStateOf(TextFieldValue("")) }
    var name by remember { mutableStateOf(defaultName) }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf("") }
    val raw = code.text.replace("-", "")
    val serverOk = server.trim().startsWith("https://") || server.trim().startsWith("http://")
    val ready = raw.length == 8 && serverOk && name.isNotBlank() && !busy
    Screen("Settings", onBack) {
        Section("Server")
        Panel(padding = 16) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Box(Modifier.size(40.dp).clip(CircleShape).background(toneOf(com.lmgsystems.smsbridge.Phase.NO_NETWORK).bg),
                    contentAlignment = Alignment.Center) {
                    Text("!", fontWeight = FontWeight.Bold, color = toneOf(com.lmgsystems.smsbridge.Phase.NO_NETWORK).fg)
                }
                Spacer(Modifier.size(12.dp))
                Column {
                    Text("Not paired", fontSize = 16.sp, fontWeight = FontWeight.Medium)
                    Text("On the server's admin page, choose Pair a phone", fontSize = 13.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
            Spacer(Modifier.height(16.dp))
            OutlinedTextField(value = server, onValueChange = { server = it; error = "" }, label = { Text("Server address") },
                placeholder = { Text("https://sms.example.com") }, singleLine = true, modifier = Modifier.fillMaxWidth(),
                supportingText = if (server.trim().startsWith("http://", ignoreCase = true)) {
                    {
                        val local = !com.lmgsystems.smsbridge.Api.secure(server).startsWith("https://")
                        Text(if (local) "Without HTTPS: use it only for tests on a local network."
                            else "The app connects with https:// — never in clear.",
                            color = if (local) Warn else MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                } else null,
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri, imeAction = ImeAction.Next))
            Spacer(Modifier.height(12.dp))
            OutlinedTextField(value = code, onValueChange = { v ->
                    val f = formatPairingCode(v.text)
                    code = TextFieldValue(f, TextRange(f.length)); error = ""
                }, label = { Text("Pairing code") }, placeholder = { Text("ABCD-2345") }, singleLine = true,
                modifier = Modifier.fillMaxWidth(),
                textStyle = MaterialTheme.typography.titleLarge.copy(fontFamily = FontFamily.Monospace, letterSpacing = 3.sp),
                supportingText = {
                    Text(when {
                        raw.isEmpty() -> "Letters and digits only; the dash is added for you"
                        raw.length < 8 -> "${8 - raw.length} characters to go"
                        else -> "Code complete"
                    }, color = if (raw.length == 8) Ok else MaterialTheme.colorScheme.onSurfaceVariant)
                },
                keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.Characters, autoCorrectEnabled = false,
                    keyboardType = KeyboardType.Ascii, imeAction = ImeAction.Next))
            Spacer(Modifier.height(4.dp))
            OutlinedTextField(value = name, onValueChange = { name = it }, label = { Text("Phone name") }, singleLine = true,
                modifier = Modifier.fillMaxWidth(), keyboardOptions = KeyboardOptions(imeAction = ImeAction.Done))
            if (error.isNotEmpty()) {
                Spacer(Modifier.height(10.dp))
                Text(error, fontSize = 13.sp, color = MaterialTheme.colorScheme.error)
            }
            Spacer(Modifier.height(16.dp))
            Button(onClick = {
                busy = true; error = ""
                onPair(server.trim().trimEnd('/'), code.text, name.trim()) { e -> busy = false; error = e?.let { "Could not pair: $it" } ?: "" }
            }, enabled = ready, modifier = Modifier.fillMaxWidth().height(48.dp)) {
                Text(if (busy) "Pairing…" else "Pair")
            }
        }
        Spacer(Modifier.height(8.dp))
        Card(shape = RoundedCornerShape(20.dp), colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surfaceVariant)) {
            Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                Text("How pairing works", fontSize = 14.sp, fontWeight = FontWeight.Medium)
                Text("The code is valid for 15 minutes and works once. Type it with or without the dash, in capitals or not: the app formats it. The server then gives this phone its own token.",
                    fontSize = 13.sp, lineHeight = 19.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
        }
    }
}

/** Keeps the server's code alphabet (no 0, 1, I, O), in capitals, with the dash after four characters. */
fun formatPairingCode(input: String): String {
    val alphabet = "ABCDEFGHJKLMNPQRSTUVWXYZ23456789"
    val c = input.uppercase().filter { it in alphabet }.take(8)
    return if (c.length > 4) c.substring(0, 4) + "-" + c.substring(4) else c
}

@Composable
private fun Screen(title: String, onBack: () -> Unit, content: @Composable () -> Unit) {
    Column(Modifier.fillMaxSize().background(MaterialTheme.colorScheme.background)) {
        Row(Modifier.fillMaxWidth().padding(start = 4.dp, end = 8.dp, top = 12.dp, bottom = 4.dp), verticalAlignment = Alignment.CenterVertically) {
            IconButton(onClick = onBack, modifier = Modifier.size(48.dp)) {
                Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back")
            }
            Text(title, fontSize = 22.sp, fontWeight = FontWeight.Medium)
        }
        Column(Modifier.verticalScroll(rememberScrollState()).padding(start = 16.dp, end = 16.dp, top = 8.dp, bottom = 24.dp),
            verticalArrangement = Arrangement.spacedBy(8.dp)) {
            content()
        }
    }
}

@Composable
private fun Section(title: String) {
    Text(title, fontSize = 14.sp, fontWeight = FontWeight.Medium, color = MaterialTheme.colorScheme.primary,
        modifier = Modifier.padding(start = 4.dp, top = 12.dp, bottom = 0.dp))
}

@Composable
private fun SwitchRow(label: String, sub: String, checked: Boolean, onChange: (Boolean) -> Unit) {
    Row(Modifier.fillMaxWidth().heightIn(min = 56.dp).padding(horizontal = 16.dp, vertical = 12.dp),
        verticalAlignment = Alignment.CenterVertically) {
        Column(Modifier.weight(1f)) {
            Text(label, fontSize = 16.sp)
            Text(sub, fontSize = 13.sp, lineHeight = 18.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        Spacer(Modifier.size(16.dp))
        Switch(checked = checked, onCheckedChange = onChange)
    }
}

@Composable
private fun InfoRow(label: String, value: String, mono: Boolean = false) {
    Row(Modifier.fillMaxWidth().heightIn(min = 52.dp).padding(horizontal = 16.dp, vertical = 12.dp),
        verticalAlignment = Alignment.CenterVertically) {
        Text(label, fontSize = 16.sp, modifier = Modifier.weight(1f))
        Text(value, fontSize = if (mono) 13.sp else 14.sp, color = MaterialTheme.colorScheme.onSurfaceVariant,
            fontFamily = if (mono) FontFamily.Monospace else FontFamily.Default)
    }
}

@Composable
private fun Badge(ok: Boolean, size: Int) {
    // The same greens and ambers as the status card (darker fills and bright marks in dark mode).
    val dark = androidx.compose.foundation.isSystemInDarkTheme()
    val bg = if (ok) (if (dark) Color(0xFF1B5236) else Color(0xFFDCF2E3)) else (if (dark) Color(0xFF5E3A08) else Color(0xFFFFE7C7))
    val fg = if (ok) (if (dark) Color(0xFF9BE3B4) else Color(0xFF146C3A)) else (if (dark) Color(0xFFFFBF73) else Color(0xFF7A4300))
    Box(Modifier.size(size.dp).clip(CircleShape).background(bg), contentAlignment = Alignment.Center) {
        if (ok) Icon(Icons.Default.Check, null, Modifier.size((size * 0.65f).dp), tint = fg)
        else Text("!", fontWeight = FontWeight.Bold, fontSize = (size * 0.55f).sp, color = fg)
    }
}
