package net.lgsystems.smsbridge

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.ServiceInfo
import android.os.BatteryManager
import android.os.Build
import android.os.IBinder
import android.os.PowerManager
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/**
 * The gateway loop: report pending results, ask the server for the next message,
 * send it, report it, repeat. Runs as a foreground service while it is on.
 */
class GatewayService : Service() {

    companion object {
        private const val CHANNEL = "gateway"
        private const val NOTIFICATION = 1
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
        }

        /** Ends the current wait at once (new delivery report, stop request). */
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
        val n = notification(getString(R.string.state_starting))
        if (Build.VERSION.SDK_INT >= 34) {
            startForeground(NOTIFICATION, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE)
        } else {
            startForeground(NOTIFICATION, n)
        }
        if (worker?.isAlive != true) {
            running = true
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
        prefs.state = getString(R.string.state_stopped)
        super.onDestroy()
    }

    private fun loop() {
        val sender = SmsSender(this)
        var failures = 0
        var greeted = false
        while (running) {
            val api = Api(prefs.server, prefs.token)
            var delay: Int
            try {
                if (!greeted) {
                    // Tells the server this phone's name and app version once per start.
                    prefs.alias = api.hello(prefs.deviceName, prefs.deviceKey).optString("alias")
                    greeted = true
                }
                flushReports(api)
                val answer = api.next(info())
                prefs.lastContact = System.currentTimeMillis()
                prefs.lastError = ""
                failures = 0
                val msg = answer.optJSONObject("message")
                if (msg == null) {
                    delay = answer.optInt("retry_after", 5)
                    setState(getString(R.string.state_waiting))
                } else {
                    val id = msg.getString("id")
                    setState(getString(R.string.state_sending, msg.getString("to")))
                    val error = sender.send(id, msg.getString("to"), msg.getString("text"))
                    prefs.addReport(id, if (error == null) "sent" else "failed", error ?: "")
                    prefs.increment(if (error == null) "sent" else "failed", today())
                    if (error != null) prefs.lastError = getString(R.string.error_sms, error)
                    flushReports(api)
                    delay = 0
                }
            } catch (e: ApiException) {
                if (e.code == 403 || e.code == 429) {
                    // Suspended by the administrator, or this address is locked out: wait, stay paired.
                    prefs.lastError = getString(R.string.error_server, e.code, e.message ?: "")
                    setState(getString(if (e.code == 403) R.string.state_suspended else R.string.state_locked))
                    pause(if (e.retryAfter > 0) minOf(e.retryAfter, 900) else 60)
                    continue
                }
                failures++
                prefs.lastError = getString(R.string.error_server, e.code, e.message ?: "")
                setState(getString(R.string.state_error))
                if (e.code == 401) {
                    // The phone was removed in the admin page: stop and ask to pair again.
                    prefs.forget()
                    running = false
                    stopSelf()
                    return
                }
                delay = backoff(failures)
            } catch (e: Exception) {
                failures++
                prefs.lastError = getString(R.string.error_network, e.message ?: e.javaClass.simpleName)
                setState(getString(R.string.state_offline))
                delay = backoff(failures)
            }
            if (api.server != prefs.server) prefs.server = api.server   // moved to https://
            if (delay > 0) pause(delay)
        }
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
        val b = registerReceiver(null, IntentFilter(Intent.ACTION_BATTERY_CHANGED)) ?: return ""
        val level = b.getIntExtra(BatteryManager.EXTRA_LEVEL, -1) * 100 / maxOf(b.getIntExtra(BatteryManager.EXTRA_SCALE, 100), 1)
        val plugged = b.getIntExtra(BatteryManager.EXTRA_PLUGGED, 0) != 0
        return "battery $level%" + if (plugged) ", charging" else ", not charging"
    }

    private fun setState(state: String) {
        prefs.state = state
        if (!running) return
        val day = today()
        val text = "$state · " + getString(R.string.sent_today, prefs.count("sent", day))
        getSystemService(NotificationManager::class.java).notify(NOTIFICATION, notification(text))
    }

    private fun notification(text: String): Notification {
        val open = PendingIntent.getActivity(this, 0, Intent(this, MainActivity::class.java),
            PendingIntent.FLAG_IMMUTABLE)
        return Notification.Builder(this, CHANNEL)
            .setSmallIcon(R.drawable.ic_stat)
            .setContentTitle(getString(R.string.app_name))
            .setContentText(text)
            .setContentIntent(open)
            .setOngoing(true)
            .build()
    }
}
