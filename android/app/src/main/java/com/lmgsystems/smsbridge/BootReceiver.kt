package com.lmgsystems.smsbridge

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent

/** Starts the gateway again after a reboot or an app update, if it was on. */
class BootReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val prefs = Prefs(context)
        val boot = intent.action == Intent.ACTION_BOOT_COMPLETED
        if (prefs.enabled && prefs.paired && (!boot || prefs.startOnBoot)) {
            ActivityLog.add(context, ActivityLog.Kind.NEUTRAL, "Gateway started",
                if (boot) "after the phone restarted" else "after the app was updated")
            GatewayService.start(context)
        }
    }
}
