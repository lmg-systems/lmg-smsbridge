package net.lgsystems.smsbridge

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent

/** Starts the gateway again after a reboot or an app update, if it was on. */
class BootReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val prefs = Prefs(context)
        if (prefs.enabled && prefs.paired) GatewayService.start(context)
    }
}
