package com.lmgsystems.smsbridge

import android.Manifest
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.view.WindowManager
import androidx.activity.ComponentActivity
import androidx.activity.compose.BackHandler
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import kotlinx.coroutines.delay
import com.lmgsystems.smsbridge.ui.ActivityScreen
import com.lmgsystems.smsbridge.ui.Bad
import com.lmgsystems.smsbridge.ui.Check
import com.lmgsystems.smsbridge.ui.Need
import com.lmgsystems.smsbridge.ui.Ok
import com.lmgsystems.smsbridge.ui.OperationModel
import com.lmgsystems.smsbridge.ui.OperationScreen
import com.lmgsystems.smsbridge.ui.PairingScreen
import com.lmgsystems.smsbridge.ui.SettingsModel
import com.lmgsystems.smsbridge.ui.SettingsScreen
import com.lmgsystems.smsbridge.ui.SmsBridgeTheme
import com.lmgsystems.smsbridge.ui.Warn
import org.json.JSONObject

class MainActivity : ComponentActivity() {

    private lateinit var prefs: Prefs

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        prefs = Prefs(this)
        enableEdgeToEdge()
        setContent {
            SmsBridgeTheme {
                Surface(Modifier.fillMaxSize(), color = MaterialTheme.colorScheme.background) {
                    Box(Modifier.safeDrawingPadding()) { App() }
                }
            }
        }
    }

    @Composable
    private fun App() {
        var screen by remember { mutableStateOf("operation") }
        var activityLive by remember { mutableStateOf(true) }
        // Re-read the preferences and the phone's state every second and whenever the service changes something.
        var now by remember { mutableLongStateOf(System.currentTimeMillis()) }
        var bump by remember { mutableIntStateOf(0) }
        val status by StatusStore.status.collectAsState()
        val activityVersion by StatusStore.activityVersion.collectAsState()
        LaunchedEffect(Unit) {
            while (true) {
                now = System.currentTimeMillis()
                applyKeepScreenOn()
                delay(1000)
            }
        }
        val askPermissions = rememberLauncherForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) {
            bump++
            if (DeviceInfo.canSendSms(this)) startGateway()
        }
        fun start() {
            val wanted = mutableListOf(Manifest.permission.SEND_SMS, Manifest.permission.RECEIVE_SMS, Manifest.permission.READ_SMS)
            if (Build.VERSION.SDK_INT >= 33) wanted.add(Manifest.permission.POST_NOTIFICATIONS)
            val missing = wanted.filter { checkSelfPermission(it) != android.content.pm.PackageManager.PERMISSION_GRANTED }
            if (missing.isEmpty()) startGateway() else askPermissions.launch(missing.toTypedArray())
        }

        BackHandler(enabled = screen != "operation") { screen = "operation" }
        @Suppress("UNUSED_EXPRESSION") bump; @Suppress("UNUSED_EXPRESSION") activityVersion

        when {
            screen == "operation" -> OperationScreen(operationModel(status, now), onSettings = { screen = "settings" },
                onPauseToggle = { GatewayService.setPaused(this, !prefs.paused); bump++ },
                onStart = { start(); bump++ },
                onCheckNow = { GatewayService.wake() },
                onActivity = { screen = "activity" })
            screen == "activity" -> ActivityScreen(operationModel(status, now), ActivityLog.recent(this, 2000),
                live = activityLive, onLive = { activityLive = it },
                onBack = { screen = "operation" })
            !prefs.paired -> PairingScreen(prefs.server.ifEmpty { "https://" },
                prefs.deviceName.ifEmpty { Build.MANUFACTURER.replaceFirstChar { it.uppercase() } + " " + Build.MODEL },
                onBack = { screen = "operation" },
                onPair = { server, code, name, done -> pair(server, code, name) { error ->
                    done(error)
                    if (error == null) { start(); screen = "operation" }
                } })
            else -> SettingsScreen(settingsModel(), onBack = { screen = "operation" },
                onSaveName = { name, done -> saveName(name) { done(it); bump++ } },
                onUnpair = {
                    GatewayService.stop(this)
                    ActivityLog.add(this, ActivityLog.Kind.NEUTRAL, "Unpaired", prefs.server)
                    prefs.forget(); bump++
                },
                onStartOnBoot = { prefs.startOnBoot = it; bump++ },
                onCounts = { prefs.countsInNotification = it; GatewayService.wake(); bump++ },
                onForwardInbound = { on ->
                    prefs.forwardInbound = on
                    if (!on) Inbound.clear(this)
                    ActivityLog.add(this, ActivityLog.Kind.NEUTRAL, if (on) "Incoming SMS forwarding on" else "Incoming SMS forwarding off",
                        if (on) "replies go to the server" else "received SMS stay only in the phone's SMS app")
                    if (on && (!Inbound.canReceive(this) || !Inbound.canRead(this))) {
                        askPermissions.launch(arrayOf(Manifest.permission.RECEIVE_SMS, Manifest.permission.READ_SMS))
                    }
                    GatewayService.wake(); bump++
                },
                onKeepScreenOn = { prefs.keepScreenOn = it; bump++ },
                onActivityDays = { prefs.activityDays = it; bump++ },
                onClearActivity = { ActivityLog.clear(this) },
                onOpenSite = { startActivity(Intent(Intent.ACTION_VIEW, Uri.parse("https://lmg-systems.com/products/lmg-smsbridge/"))) },
                onQuit = { quit() })
        }
    }

    /** Stop the gateway and quit: the service stops, it will not start again by itself, and the app closes. */
    private fun quit() {
        prefs.enabled = false
        if (GatewayService.isRunning()) ActivityLog.add(this, ActivityLog.Kind.NEUTRAL, "Gateway stopped", "closed from the app")
        GatewayService.stop(this)
        finishAndRemoveTask()
        window.decorView.postDelayed({ android.os.Process.killProcess(android.os.Process.myPid()) }, 500)
    }

    private fun startGateway() {
        prefs.enabled = true
        if (!GatewayService.isRunning()) {
            ActivityLog.add(this, ActivityLog.Kind.NEUTRAL, "Gateway started", "from the app")
            GatewayService.start(this)
        }
    }

    private fun operationModel(status: GatewayStatus, now: Long): OperationModel {
        val day = GatewayService.today()
        val usage = try { JSONObject(prefs.phoneUsage) } catch (e: Exception) { null }
        val net = DeviceInfo.network(this)
        val battery = DeviceInfo.battery(this)
        val defaultSms = DeviceInfo.defaultSmsApp(this)
        val serverDown = status.phase == Phase.SERVER_UNREACHABLE || status.phase == Phase.SERVER_ERROR
        val checks = listOf(
            Check("Server",
                when { serverDown -> "No answer"; status.lastContact == 0L -> "—"; else -> "Reachable" },
                when {
                    serverDown -> status.detail.ifEmpty { "trying again" }.take(60)
                    status.latencyMs >= 0 -> "${status.latencyMs} ms · " + if (prefs.server.startsWith("https")) "HTTPS" else "HTTP"
                    else -> "not contacted yet"
                },
                if (serverDown) Bad else if (status.lastContact == 0L) Warn else Ok),
            Check("Mobile network",
                when { net.airplane -> "Airplane mode"; !net.hasService -> "No signal"
                    else -> listOf(net.operator.ifEmpty { "Network" }, net.type).filter { it.isNotEmpty() }.joinToString(" · ") },
                when { net.signal != null && net.hasService -> "signal " + listOf("none", "poor", "fair", "good", "great")[net.signal.coerceIn(0, 4)] + " (${net.signal} of 4)"
                    !net.hasService -> "messages wait on the server"; else -> "signal unknown" },
                if (!net.hasService) Warn else if ((net.signal ?: 4) <= 1) Warn else Ok),
            Check("SMS",
                when { !DeviceInfo.canSendSms(this) -> "No permission"; defaultSms == null -> "No default SMS app"; else -> "Ready" },
                when { !DeviceInfo.canSendSms(this) -> "allow it in Settings"; defaultSms == null -> "choose one in Settings"
                    else -> "permission granted · $defaultSms" },
                if (DeviceInfo.canSendSms(this) && defaultSms != null) Ok else Bad),
            Check("Battery",
                battery?.let { "${it.level} %" } ?: "—",
                (battery?.let { if (it.charging) "charging" else "not charging" } ?: "") +
                    if (DeviceInfo.notOptimised(this)) " · not optimised" else " · optimised by Android",
                when { battery == null -> Warn; !DeviceInfo.notOptimised(this) -> Warn; !battery.charging && battery.level < 20 -> Bad; else -> Ok }),
        )
        val limitParts = mutableListOf<String>()
        usage?.let { u ->
            listOf("limit_hour" to "an hour", "limit_day" to "a day", "limit_week" to "a week", "limit_month" to "in 30 days")
                .forEach { (k, label) -> if (u.optInt(k) > 0) limitParts.add("${u.optInt(k)} $label") }
            if (u.optInt("min_interval") > 0) limitParts.add("${u.optInt("min_interval")} s between messages")
            if (u.optString("window").isNotEmpty()) limitParts.add("sends ${u.optString("window")}")
        }
        return OperationModel(
            paired = prefs.paired,
            phoneName = prefs.alias.ifEmpty { prefs.deviceName },
            serverHost = Uri.parse(prefs.server).host ?: prefs.server,
            running = GatewayService.isRunning(),
            paused = prefs.paused,
            status = status,
            checks = checks,
            sent = prefs.count("sent", day), delivered = prefs.count("delivered", day), failed = prefs.count("failed", day) + prefs.count("undelivered", day),
            usedDay = usage?.optInt("used_day"), limitDay = usage?.optInt("limit_day"),
            limitsText = if (limitParts.isEmpty()) "" else "Limits set on the server: " + limitParts.joinToString(", ") + ".",
            activity = ActivityLog.recent(this),
            activityDays = prefs.activityDays,
            now = now,
        )
    }

    private fun settingsModel(): SettingsModel {
        val defaultSms = DeviceInfo.defaultSmsApp(this)
        val notOptimised = DeviceInfo.notOptimised(this)
        return SettingsModel(
            server = prefs.server, phoneName = prefs.deviceName, alias = prefs.alias,
            startOnBoot = prefs.startOnBoot, countsInNotification = prefs.countsInNotification, keepScreenOn = prefs.keepScreenOn,
            forwardInbound = prefs.forwardInbound,
            inboundNote = when {
                !prefs.serverInbound -> "Switched off on the server for this phone"
                !prefs.forwardInbound -> "Received SMS stay only in the phone's SMS app"
                !Inbound.canReceive(this) -> "Needs the Receive SMS permission"
                else -> "${Inbound.forwardedToday(this)} forwarded today" +
                    Inbound.waiting(this).size.let { if (it > 0) " · $it waiting" else "" }
            },
            needs = listOf(
                Need(DeviceInfo.canSendSms(this), "Send SMS", if (DeviceInfo.canSendSms(this)) "Permission granted" else "Without it nothing can be sent",
                    "Allow") { openAppSettings() },
                Need(Inbound.canReceive(this) && Inbound.canRead(this), "Receive and read SMS",
                    if (Inbound.canReceive(this) && Inbound.canRead(this)) "Replies are forwarded to the server"
                    else "Without it replies stay on the phone", "Allow") { openAppSettings() },
                Need(DeviceInfo.canNotify(this), "Notifications", "Shows that the gateway is running", "Allow") { openAppSettings() },
                Need(notOptimised, "Not battery optimised",
                    if (notOptimised) "Android will not stop the gateway" else "Android may stop the gateway when the screen is off", "Allow") {
                    startActivity(Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS, Uri.parse("package:$packageName")))
                },
                Need(defaultSms != null, "Default SMS app", defaultSms?.let { "$it — needed by Android to send" } ?: "Android refuses to send without one",
                    "Choose") { startActivity(Intent(Settings.ACTION_MANAGE_DEFAULT_APPS_SETTINGS)) },
            ),
            activityDays = prefs.activityDays,
            appVersion = BuildConfig.VERSION_NAME,
            serverVersion = prefs.serverVersion,
            deviceKey = prefs.deviceKey,
            clients = try {
                val a = org.json.JSONArray(prefs.servedClients)
                (0 until a.length()).map { a.getJSONObject(it).let { c -> c.optString("name") to c.optString("username") } }
            } catch (e: Exception) { null },
        )
    }

    private fun openAppSettings() =
        startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:$packageName")))

    private fun pair(server: String, code: String, name: String, done: (String?) -> Unit) {
        Thread {
            try {
                val api = Api(server)
                val answer = api.pair(code, name, prefs.deviceKey)
                runOnUiThread {
                    prefs.server = api.server
                    prefs.deviceName = answer.optString("name", name)
                    prefs.alias = answer.optString("alias")
                    prefs.token = answer.getString("token")
                    prefs.paused = false
                    ActivityLog.add(this, ActivityLog.Kind.OK, "Paired", Uri.parse(api.server).host ?: api.server)
                    done(null)
                }
            } catch (e: Exception) {
                runOnUiThread { done(e.message ?: e.javaClass.simpleName) }
            }
        }.start()
    }

    private fun saveName(name: String, done: (String?) -> Unit) {
        Thread {
            try {
                val answer = Api(prefs.server, prefs.token).hello(name, prefs.deviceKey)
                runOnUiThread {
                    prefs.deviceName = answer.optString("name", name)
                    prefs.alias = answer.optString("alias")
                    done(null)
                }
            } catch (e: Exception) {
                runOnUiThread { done(e.message ?: e.javaClass.simpleName) }
            }
        }.start()
    }

    /** "Keep the screen on while charging": only while this screen is open and the phone is on the charger. */
    private fun applyKeepScreenOn() {
        val on = prefs.keepScreenOn && DeviceInfo.battery(this)?.charging == true
        if (on) window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
        else window.clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
    }
}
