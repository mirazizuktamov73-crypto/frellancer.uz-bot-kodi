package uz.nuqta.cache;

import android.app.Activity;
import android.os.Bundle;
import android.widget.TextView;

public final class MainActivity extends Activity {
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        TextView greeting = new TextView(this);
        greeting.setText("NUQTA runner smoke test");
        setContentView(greeting);
    }
}
