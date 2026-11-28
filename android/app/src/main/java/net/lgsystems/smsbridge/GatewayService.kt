package net.lgsystems.smsbridge

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.graphics.drawable.Icon
import android.os.Build
import android.os.IBinder
import android.os.PowerManager
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/**
 * The gateway loop: report pending results, ask the server for the next message,
 * send it, report it, repeat. Runs as a foreground service while it is on; while paused
 * it stays on but does not ask for messages.
 */
class GatewayService : Service() {

    companion object {
        private const val CHANNEL = "gateway"
        private const val NOTIFICATION = 1
        private const val ACTION_PAUSE = "net.lgsystems.smsbridge.PAUSE"
        private const val ACTION_RESUME = "net.lgsystems.smsbridge.RESUME"
        private val lock = Object()
        @Volatile private var running = false
        @Volatile private var wakeRequested = false

        fun start(context: Context) {
            context.startForegroundService(Intent(context, GatewayService::class.java))
        }

        fun stop(context: Context) {
            running = false
            wake()
            context.stopService(Intent(context, GatewayService::class.java))
            StatusStore.set(Phase.STOPPED)
        }

        /** Pauses or resumes asking for messages (the service stays on). */
        fun setPaused(context: Context, paused: Boolean) {
            val prefs = Prefs(context)
            if (prefs.paused == paused) return
            prefs.paused = paused
            ActivityLog.add(context, ActivityLog.Kind.NEUTRAL, if (paused) "Paused" else "Resumed",
                if (paused) "no messages are asked for until you resume" else "")
            wake()
        }

        /** Ends the current wait at once (new delivery report, Check now, pause, stop). */
        fun wake() {
            synchronized(lock) {
                wakeRequested = true
                lock.notifyAll()
            }
        }

        fun isRunning() = running
        fun today(): String = SimpleDateFormat("yyyyMMdd", Locale.US).format(Date())
    }

    private lateinit var prefs: Prefs
    private var worker: Thread? = null
    private var wakeLock: PowerManager.WakeLock? = null

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onCreate() {
        super.onCreate()
        prefs = Prefs(this)
        val nm = getSystemService(NotificationManager::class.java)
        nm.createNotificationChannel(NotificationChannel(CHANNEL, getString(R.string.channel_name),
            NotificationManager.IMPORTANCE_LOW))
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        when (intent?.action) {
            ACTION_PAUSE -> setPaused(this, true)
            ACTION_RESUME -> setPaused(this, false)
        }
        val n = notification()
        if (Build.VERSION.SDK_INT >= 34) {
            startForeground(NOTIFICATION, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE)
        } else {
            startForeground(NOTIFICATION, n)
        }
        if (worker?.isAlive != true) {
            running = true
            StatusStore.set(Phase.STARTING)
            wakeLock = (getSystemService(POWER_SERVICE) as PowerManager)
                .newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "smsbridge:gateway").apply { acquire() }
            worker = Thread({ loop() }, "gateway").apply { start() }
        }
        return START_STICKY
    }

    override fun onDestroy() {
        running = false
        wake()
        wakeLock?.let { if (it.isHeld) it.release() }
        StatusStore.set(Phase.STOPPED)
        super.onDestroy()
    }

    private fun loop() {
        val sender = SmsSender(this)
        var failures = 0
        var greeted = false
        var lastProblem: Phase? = null
        while (running) {
            val api = Api(prefs.server, prefs.token)
            if (prefs.paused) {
                // Paused: tell the server (it shows "paused") and keep in touch every minute; take no messages.
                setPhase(Phase.PAUSED)
                try {
                    val started = System.currentTimeMillis()
                    keep(api.hello(prefs.deviceName, prefs.deviceKey, paused = true))
                    StatusStore.contact(System.currentTimeMillis() - started)
                    prefs.lastContact = System.currentTimeMillis()
                } catch (e: Exception) {
                    prefs.lastError = getString(R.string.error_network, e.message ?: e.javaClass.simpleName)
                }
                pause(60)
                continue
            }
            var delay: Int
            val network = DeviceInfo.network(this)
            try {
                if (!greeted) {
                    // Tells the server this phone's name and app version once per start.
                    keep(api.hello(prefs.deviceName, prefs.deviceKey, paused = false))
                    greeted = true
                }
                flushReports(api)
                if (!network.hasService) {
                    // No mobile network: a message taken now would only fail. Keep in touch, take none.
                    val started = System.currentTimeMillis()
                    keep(api.hello(prefs.deviceName, prefs.deviceKey, paused = false))
                    StatusStore.contact(System.currentTimeMillis() - started)
                    prefs.lastContact = System.currentTimeMillis()
                    if (lastProblem != Phase.NO_NETWORK) {
                        ActivityLog.add(this, ActivityLog.Kind.WARN, "No mobile network",
                            if (network.airplane) "airplane mode is on" else "no signal — messages wait on the server")
                    }
                    lastProblem = Phase.NO_NETWORK
                    failures = 0
                    setPhase(Phase.NO_NETWORK, nextTryAt = System.currentTimeMillis() + 15_000)
                    pause(15)
                    continue
                }
                val started = System.currentTimeMillis()
                val answer = api.next(info(), network.toJson())
                StatusStore.contact(System.currentTimeMillis() - started)
                prefs.lastContact = System.currentTimeMillis()
                prefs.lastError = ""
                answer.optJSONObject("phone")?.let { prefs.phoneUsage = it.toString() }
                answer.optString("server_version").takeIf { it.isNotEmpty() }?.let { prefs.serverVersion = it }
                answer.optJSONArray("clients")?.let { prefs.servedClients = it.toString() }
                if (lastProblem == Phase.NO_NETWORK) {
                    ActivityLog.add(this, ActivityLog.Kind.OK, "Mobile network back", listOf(network.operator, network.type).filter { it.isNotEmpty() }.joinToString(" · "))
                } else if (lastProblem == Phase.SUSPENDED) {
                    ActivityLog.add(this, ActivityLog.Kind.OK, "Resumed on the server", "the administrator turned this phone back on")
                } else if (lastProblem == Phase.LOCKED) {
                    ActivityLog.add(this, ActivityLog.Kind.OK, "No longer locked out", "the server accepts this phone again")
                } else if (failures > 0 || lastProblem != null) {
                    ActivityLog.add(this, ActivityLog.Kind.OK, "Server answers again",
                        if (failures > 0) "after $failures ${if (failures == 1) "try" else "tries"}" else "")
                }
                failures = 0
                lastProblem = null
                val msg = answer.optJSONObject("message")
                if (msg == null) {
                    delay = answer.optInt("retry_after", 5)
                    setPhase(Phase.ONLINE, nextTryAt = System.currentTimeMillis() + delay * 1000L)
                } else {
                    send(api, sender, msg)
                    delay = 0
                }
            } catch (e: ApiException) {
                if (e.code == 403 || e.code == 429) {
                    // Suspended by the administrator, or this address is locked out: wait, stay paired.
                    val phase = if (e.code == 403) Phase.SUSPENDED else Phase.LOCKED
                    if (lastProblem != phase) {
                        ActivityLog.add(this, ActivityLog.Kind.WARN,
                            if (e.code == 403) "Suspended on the server" else "Locked out by the server",
                            if (e.code == 403) "the administrator can resume this phone" else "too many failed attempts from this address")
                    }
                    lastProblem = phase
                    prefs.lastError = getString(R.string.error_server, e.code, e.message ?: "")
                    val wait = if (e.retryAfter > 0) minOf(e.retryAfter, 900) else 60
                    setPhase(phase, nextTryAt = System.currentTimeMillis() + wait * 1000L)
                    pause(wait)
                    continue
                }
                failures++
                prefs.lastError = getString(R.string.error_server, e.code, e.message ?: "")
                if (e.code == 401) {
                    // The phone was removed in the admin page: stop and ask to pair again.
                    ActivityLog.add(this, ActivityLog.Kind.ERROR, "Removed from the server", "pair this phone again to use it")
                    prefs.forget()
                    running = false
                    StatusStore.set(Phase.STOPPED)
                    stopSelf()
                    return
                }
                delay = backoff(failures)
                if (failures == 1) ActivityLog.add(this, ActivityLog.Kind.WARN, "Server error ${e.code}", e.message ?: "")
                lastProblem = Phase.SERVER_ERROR
                setPhase(Phase.SERVER_ERROR, e.message ?: "", System.currentTimeMillis() + delay * 1000L)
            } catch (e: Exception) {
                failures++
                prefs.lastError = getString(R.string.error_network, e.message ?: e.javaClass.simpleName)
                delay = backoff(failures)
                if (failures == 1) {
                    ActivityLog.add(this, ActivityLog.Kind.WARN, "Server did not answer", e.message ?: e.javaClass.simpleName)
                }
                lastProblem = Phase.SERVER_UNREACHABLE
                setPhase(Phase.SERVER_UNREACHABLE, e.message ?: "", System.currentTimeMillis() + delay * 1000L)
            }
            if (api.server != prefs.server) prefs.server = api.server   // moved to https://
            if (delay > 0) pause(delay)
        }
    }

    private fun send(api: Api, sender: SmsSender, msg: org.json.JSONObject) {
        val id = msg.getString("id")
        val to = msg.getString("to")
        val masked = maskNumber(to)
        val client = msg.optString("client")
        StatusStore.message(MessageProgress(masked, client, 1))
        ActivityLog.add(this, ActivityLog.Kind.INFO, "Message received from the server",
            if (client.isNotEmpty()) "client $client" else "")
        setPhase(Phase.SENDING)
        val started = System.currentTimeMillis()
        val error = sender.send(id, to, msg.getString("text"))
        val secs = String.format(Locale.US, "%.1f", (System.currentTimeMillis() - started) / 1000.0)
        prefs.addReport(id, if (error == null) "sent" else "failed", error ?: "")
        prefs.increment(if (error == null) "sent" else "failed", today())
        if (error == null) {
            StatusStore.step(id, 2)
            ActivityLog.add(this, ActivityLog.Kind.INFO, "Sent to the operator",
                "${sender.lastParts} SMS part${if (sender.lastParts == 1) "" else "s"} · $secs s · to $masked")
        } else {
            prefs.lastError = getString(R.string.error_sms, error)
            StatusStore.step(id, 2, failed = true)
            ActivityLog.add(this, ActivityLog.Kind.ERROR, "Not sent to $masked", SmsSender.describe(error))
        }
        flushReports(api)
        StatusStore.step(id, 4, failed = error != null)
    }

    /** Keeps what a hello answer says about this phone: alias, server version, clients served. */
    private fun keep(hello: org.json.JSONObject) {
        prefs.alias = hello.optString("alias")
        hello.optString("server_version").takeIf { it.isNotEmpty() }?.let { prefs.serverVersion = it }
        hello.optJSONArray("clients")?.let { prefs.servedClients = it.toString() }
    }

    private fun backoff(failures: Int) = minOf(5 * (1 shl minOf(failures - 1, 4)), 60)

    private fun pause(seconds: Int) {
        synchronized(lock) {
            wakeRequested = false
            val until = System.currentTimeMillis() + seconds * 1000L
            while (running && !wakeRequested) {
                val left = until - System.currentTimeMillis()
                if (left <= 0) break
                lock.wait(left)
            }
        }
    }

    /** Sends the queued reports. 404/409 answers are final, so those reports are dropped. */
    private fun flushReports(api: Api) {
        for (r in prefs.reports()) {
            try {
                api.report(r.getString("id"), r.getString("status"), r.optString("error"))
                prefs.removeReport(r)
            } catch (e: ApiException) {
                if (e.code == 404 || e.code == 409) prefs.removeReport(r) else throw e
            }
        }
    }

    private fun info(): String {
        val b = DeviceInfo.battery(this) ?: return ""
        return "battery ${b.level}%" + if (b.charging) ", charging" else ", not charging"
    }

    private fun setPhase(phase: Phase, detail: String = "", nextTryAt: Long = 0) {
        StatusStore.set(phase, detail, nextTryAt)
        if (running) getSystemService(NotificationManager::class.java).notify(NOTIFICATION, notification())
    }

    private fun notification(): Notification {
        val status = StatusStore.status.value
        val day = today()
        val sent = prefs.count("sent", day)
        val title = phaseTitle(status.phase) + if (prefs.countsInNotification && status.phase in
            setOf(Phase.ONLINE, Phase.SENDING, Phase.PAUSED)) " · $sent sent today" else ""
        val text = if (prefs.countsInNotification) {
            // Failed = not sent by the phone + not delivered by the operator, the same as the main screen.
            "${prefs.count("delivered", day)} delivered, ${prefs.count("failed", day) + prefs.count("undelivered", day)} failed"
        } else ""
        val open = PendingIntent.getActivity(this, 0, Intent(this, MainActivity::class.java),
            PendingIntent.FLAG_IMMUTABLE)
        val paused = prefs.paused
        val toggle = PendingIntent.getService(this, 1,
            Intent(this, GatewayService::class.java).setAction(if (paused) ACTION_RESUME else ACTION_PAUSE),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
        return Notification.Builder(this, CHANNEL)
            .setSmallIcon(R.drawable.ic_stat)
            .setContentTitle(title)
            .setContentText(text)
            .setContentIntent(open)
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .addAction(Notification.Action.Builder(Icon.createWithResource(this, R.drawable.ic_stat),
                if (paused) "Resume" else "Pause", toggle).build())
            .build()
    }
}

/** Short name of a phase, as the notification and the main screen show it. */
fun phaseTitle(phase: Phase): String = when (phase) {
    Phase.STOPPED -> "Stopped"
    Phase.STARTING -> "Starting"
    Phase.ONLINE -> "Online"
    Phase.SENDING -> "Sending"
    Phase.PAUSED -> "Paused"
    Phase.NO_NETWORK -> "No mobile network"
    Phase.SERVER_UNREACHABLE -> "Server unreachable"
    Phase.SERVER_ERROR -> "Server error"
    Phase.SUSPENDED -> "Suspended on the server"
    Phase.LOCKED -> "Locked out"
}
