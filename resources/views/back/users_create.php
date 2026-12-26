<?php

// Add your custom css files here. (will located in header)
$extra_links_header = '' ;

// Add your custom js files here. (will located in footer)
$extra_links_footer = '' ;

// call the header include.
include 'layout/header.php' ;

$style_of_label = 'float:left;font-size:19px;font-weight:normal;margin-top:20px;' ;

echo '
<!-- page content -->
<div class="right_col" role="main">

    <div style="width: 100%;height: 80px;padding: 10px 0;" >
      <center>
         <h3 style="text-align:center;">
             '.e($title_of_page).'
         </h3>
      </center>
    </div>

    <center>
    <div class="col-md-6 col-sm-12 col-xs-12" style="float:none;margin-bottom:100px;" >

        <form method="POST" action="'.route('users.store').'" >
            <input type="hidden" name="_token" value="'.csrf_token().'" >

            <label for="staff_name" style="'.$style_of_label.'" > * Name (no other account can have the same name) </label>
            <input id="staff_name" type="text" name="name" value="'.e(old('name')).'" required maxlength="255" class="form-control" autocomplete="off" >

            <label for="staff_email" style="'.$style_of_label.'" > * Email (used to sign in) </label>
            <input id="staff_email" type="email" name="email" value="'.e(old('email')).'" required maxlength="255" class="form-control" autocomplete="off" >

            <label for="staff_phone" style="'.$style_of_label.'" > * Phone Number (8 to 15 digits) </label>
            <input id="staff_phone" type="text" name="phone" value="'.e(old('phone')).'" required maxlength="16" class="form-control" autocomplete="off" >

            <label for="staff_level" style="'.$style_of_label.'" > * Access Level </label>
            <select id="staff_level" name="level_of_user" required class="form-control" >' ;

                foreach( \App\Models\User::levelsOfStaff() as $level => $level_name )
                {
                    echo '
                <option value="'.$level.'"'.( (string) $level === old('level_of_user') ? ' selected' : '' ).' >'.$level_name.'</option>' ;
                }

                echo '
            </select>
            <p style="text-align:left;margin-top:5px;" >
                User: patients, appointments and financials.
                <br>
                Admin: the same, and also health records and their own settings.
            </p>

            <label for="staff_password" style="'.$style_of_label.'" > * First Password | Minimum 8 Characters </label>
            <input id="staff_password" type="password" name="password" value="" required minlength="8" class="form-control" autocomplete="new-password" >

            <label for="staff_password_confirmation" style="'.$style_of_label.'" > * Re-Type the First Password </label>
            <input id="staff_password_confirmation" type="password" name="password_confirmation" value="" required minlength="8" class="form-control" autocomplete="new-password" >

            <p style="text-align:left;margin-top:20px;" >
                The new account starts with a copy of your settings (doctors, prices, lists and menu titles).
                You can change this copy later in "Users Management".
            </p>

            <button type="submit" class="btn btn-success btn-group-justified" style="margin-top:20px;font-size:27px;" >
                <i class="fa fa-user-plus" aria-hidden="true"></i> Add Staff Member
            </button>
        </form>

    </div>
    </center>

</div>
<!-- /page content -->' ;

// Call the footer include.
include 'layout/footer.php' ;
